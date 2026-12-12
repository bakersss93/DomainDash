<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaRequest;
use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Halo\HaloPsaClient;
use Illuminate\Support\Facades\Log;

/**
 * Customer request buttons: what Barracuda's API cannot do (release, allow/block, policy changes, reporting a message)
 * becomes a HaloPSA ticket, created the same way as the internet requests (ticket type found through the Settings >
 * HaloPSA > Tickets mapping whose service category is the configured one, default "Email security").
 */
class BarracudaRequests
{
    public const PERMISSIONS = [
        'release' => 'barracuda.request.release',
        'report-suspicious' => 'barracuda.request.report-suspicious',
        'allowblock' => 'barracuda.request.allowblock',
        'policy' => 'barracuda.request.policy',
    ];

    /** Largest pasted header block accepted (bytes). */
    public const MAX_HEADERS = 8000;

    public static function permission(string $type): ?string
    {
        return self::PERMISSIONS[$type] ?? null;
    }

    /** May the user raise this type of request (switch on, permission held)? */
    public static function allowed(User $user, string $type): bool
    {
        $perm = self::permission($type);

        return $perm !== null && BarracudaSettings::requestEnabled($type) && $user->can($perm) && $user->can('barracuda.view');
    }

    /** Validation rules per type. */
    public static function rules(string $type): array
    {
        return match ($type) {
            'release' => [
                'recipient' => ['required', 'string', 'max:255'], 'sender' => ['required', 'string', 'max:255'], 'subject' => ['required', 'string', 'max:300'],
                'received' => ['required', 'string', 'max:100'], 'reason' => ['required', 'string', 'max:2000'],
            ],
            'report-suspicious' => [
                'sender' => ['required', 'string', 'max:255'], 'subject' => ['required', 'string', 'max:300'], 'received' => ['required', 'string', 'max:100'],
                'concern' => ['required', 'string', 'max:2000'], 'headers' => ['nullable', 'string', 'max:'.self::MAX_HEADERS],
            ],
            'allowblock' => [
                'address' => ['required', 'string', 'max:255'], 'action' => ['required', 'in:allow,block'], 'scope' => ['required', 'in:user,domain'],
                'reason' => ['required', 'string', 'max:2000'],
            ],
            'policy' => ['details' => ['required', 'string', 'max:3000']],
            default => [],
        };
    }

    /** @return string error text, or null on success */
    public function submit(Client $client, User $user, string $type, array $data): ?string
    {
        [$subject, $details, $summary] = $this->compose($client, $user, $type, $data);

        $error = $this->createTicket($client, $subject, $details, $ticketId);
        if ($error !== null) {
            return $error;
        }

        BarracudaRequest::query()->create([
            'client_id' => $client->id, 'user_id' => $user->id, 'type' => $type,
            'summary' => mb_substr($summary, 0, 255), 'halo_ticket_id' => $ticketId !== null ? mb_substr((string) $ticketId, 0, 40) : null,
        ]);

        AuditLogger::logSystem('barracuda.request.'.str_replace('-', '_', $type), "Customer raised a Barracuda request ({$type}) for client {$client->id}.", [
            'function' => 'customer-barracuda-request', 'client_id' => $client->id, 'user_id' => $user->id,
        ], ['new_values' => ['type' => $type, 'ticket' => $ticketId]]);

        return null;
    }

    /** @return array{0:string,1:string,2:string} subject, ticket body, short history summary (no pasted content) */
    private function compose(Client $client, User $user, string $type, array $d): array
    {
        // HaloPSA may render ticket details as HTML: escape everything a customer typed (and strip control characters)
        // so pasted markup shows as text in the agent's view instead of rendering.
        $clean = fn (?string $v) => e(preg_replace('/[^\P{C}\n\t]/u', '', trim((string) $v)) ?? '');
        $raw = $d; // summaries are stored in DomainDash and escaped when displayed, so they use the raw values
        $d = array_map(fn ($v) => is_string($v) ? $clean($v) : $v, $d);
        $by = 'Requested by: '.$clean($user->name).' ('.$clean($user->email).")\nClient: ".$clean($client->business_name)."\n";
        $line = fn (string $label, ?string $v) => $label.': '.(trim((string) $v) !== '' ? trim((string) $v) : 'Not given')."\n";

        return match ($type) {
            'release' => [
                'Barracuda: release quarantined message', "Request to release a quarantined message\n".$by.$line('Recipient', $d['recipient']).$line('Sender', $d['sender'])
                    .$line('Subject', $d['subject']).$line('Date received', $d['received']).$line('Reason', $d['reason']),
                'Release: '.mb_substr((string) $raw['subject'], 0, 150),
            ],
            'report-suspicious' => [
                'Barracuda: suspicious email reported', "Suspicious email reported\n".$by.$line('Sender', $d['sender']).$line('Subject', $d['subject'])
                    .$line('Received', $d['received']).$line('What looks wrong', $d['concern'])
                    .(trim((string) ($d['headers'] ?? '')) !== '' ? "Message headers (pasted by the user):\n".trim((string) $d['headers'])."\n" : ''),
                'Suspicious: '.mb_substr((string) $raw['subject'], 0, 150),
            ],
            'allowblock' => [
                'Barracuda: '.($d['action'] === 'block' ? 'block' : 'allow').' sender request', "Allow / block list change request\n".$by.$line('Address or domain', $d['address'])
                    .$line('Action', (string) $d['action']).$line('Scope', (string) $d['scope']).$line('Reason', $d['reason']),
                ucfirst((string) $raw['action']).' '.mb_substr((string) $raw['address'], 0, 150).' ('.$raw['scope'].')',
            ],
            default => [
                'Barracuda: filter / policy change request', "Filter / policy change request\n".$by.$line('Details', $d['details']),
                'Policy change: '.mb_substr(preg_replace('/\s+/', ' ', (string) $raw['details']) ?? '', 0, 150),
            ],
        };
    }

    /** Create the Halo ticket; returns an error string or null. */
    private function createTicket(Client $client, string $subject, string $details, &$ticketId = null): ?string
    {
        $halo = Setting::get('halo', []);
        $halo = is_array($halo) ? $halo : [];

        if (! $client->halopsa_reference) {
            return 'Your account is not linked to our support system yet. Please contact us directly.';
        }
        if (trim((string) ($halo['base_url'] ?? '')) === '') {
            return 'Support ticketing is not configured yet. Please contact us directly.';
        }

        $category = BarracudaSettings::ticketCategory();
        $mapping = null;
        foreach ((array) ($halo['ticket_type_mappings'] ?? []) as $m) {
            if (! is_array($m) || (int) ($m['halo_ticket_type_id'] ?? 0) <= 0 || strcasecmp(trim((string) ($m['service_category'] ?? '')), $category) !== 0) {
                continue;
            }
            $mapping ??= $m;
            if (strcasecmp(trim((string) ($m['ticket_type'] ?? '')), 'Service Request') === 0) {
                $mapping = $m;
                break;
            }
        }
        if ($mapping === null) {
            return 'No ticket type is configured for email security requests. Please contact us directly.';
        }

        try {
            $result = app(HaloPsaClient::class)->createTicket([
                'summary' => $subject,
                'details' => $details,
                'client_id' => (int) $client->halopsa_reference,
                'tickettype_id' => (int) $mapping['halo_ticket_type_id'],
            ]);
            $ticketId = $result['id'] ?? $result['ticket_id'] ?? null;
            $ticketId = is_scalar($ticketId) ? $ticketId : null;
        } catch (\Throwable $e) {
            Log::warning('Barracuda request ticket failed', ['client' => $client->id, 'error' => $e->getMessage()]);

            return 'We could not log your request right now. Please try again later or contact us directly.';
        }

        return null;
    }
}
