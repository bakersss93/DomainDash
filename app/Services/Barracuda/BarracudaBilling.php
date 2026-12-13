<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaBillingLink;
use App\Models\BarracudaProduct;
use App\Models\Client;
use App\Models\Setting;
use App\Services\Halo\HaloPsaClient;
use App\Services\Microsoft\Licensing\M365Billing;
use App\Support\SyncErrorSanitizer;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Staff-only comparison of the Barracuda products a client has with what HaloPSA bills (modelled on M365Billing).
 * A product (client + product code) is linked to ONE recurring invoice line. Customers never see any of this.
 *
 * Status per product: linked | unlinked | line_inactive | not_active (billed, but the product is not active or is a
 * trial) | quantity_mismatch (only when an account-level user count is available, see BarracudaWidgets::reportedQuantity).
 * BarracudaONE exposes no seat or licence counts, so by default only link and status are compared.
 */
class BarracudaBilling
{
    public const SETTING = 'barracuda_billing';

    public static function settings(): array
    {
        $s = (array) Setting::get(self::SETTING, []);

        return [
            'flag_unbilled' => filter_var($s['flag_unbilled'] ?? true, FILTER_VALIDATE_BOOL),
        ];
    }

    public static function haloProblem(?Client $client = null): ?string
    {
        return M365Billing::haloProblem($client);
    }

    /**
     * One entry per product the client has plus one per link whose product is gone.
     *
     * @return list<array{product:string,name:string,state:?string,trial:bool,active:bool,link:?BarracudaBillingLink,status:string,billed:?int,reported:?int,delta:?int}>
     */
    public static function rowsFor(Client $client, ?BarracudaAccount $account = null, bool $preloaded = false): array
    {
        if (! $preloaded) {
            $account = BarracudaAccount::query()->where('client_id', $client->id)->first();
        }
        $products = $account ? ($preloaded ? $account->products->reject(fn ($p) => in_array($p->product, app(BarracudaProductTypes::class)->disabledCodes(), true))->keyBy('product') : $account->products()->visible()->get()->keyBy('product')) : collect();
        // Links of a disabled product are ignored (not flagged, not counted); they are kept and return when it is re-enabled.
        $off = app(BarracudaProductTypes::class)->disabledCodes();
        $links = BarracudaBillingLink::query()->where('client_id', $client->id)->when($off !== [], fn ($q) => $q->whereNotIn('product', $off))->get()->keyBy('product');
        $reported = $account ? BarracudaWidgets::reportedQuantity((array) ($preloaded
            ? $account->reports->firstWhere('report', 'ValueReport')?->widgets
            : $account->reports()->where('report', 'ValueReport')->value('widgets'))) : null;

        $rows = [];
        foreach ($products as $code => $p) {
            $rows[] = self::row($code, $p, $links->get($code), $reported);
        }
        foreach ($links as $code => $link) {
            if (! $products->has($code)) {
                $rows[] = self::row($code, null, $link, $reported);
            }
        }

        return $rows;
    }

    private static function row(string $code, ?BarracudaProduct $p, ?BarracudaBillingLink $link, ?int $reported): array
    {
        $active = $p?->isActive() ?? false;
        $status = match (true) {
            $link === null => $active ? 'unlinked' : 'none',
            $link->line_inactive => 'line_inactive',
            ! $active => 'not_active',
            default => 'linked',
        };

        $emailProduct = $p?->category === 'EmailProtection';
        $quantity = $emailProduct ? $reported : null;
        $delta = null;
        if ($status === 'linked' && $quantity !== null && $link?->billed_quantity !== null) {
            $delta = $quantity - (int) $link->billed_quantity;
            $status = $delta !== 0 ? 'quantity_mismatch' : 'linked';
        }

        return [
            'product' => $code,
            'name' => app(BarracudaProductTypes::class)->name($code),
            'state' => $p?->state, 'trial' => (bool) $p?->is_trial, 'active' => $active,
            'link' => $link, 'status' => $status, 'billed' => $link?->billed_quantity, 'reported' => $quantity, 'delta' => $delta,
        ];
    }

    /** Count of flagged rows for one client (for the list and the banner). */
    public static function flagged(array $rows): int
    {
        $flagUnbilled = self::settings()['flag_unbilled'];

        return count(array_filter($rows, fn ($r) => in_array($r['status'], ['line_inactive', 'not_active', 'quantity_mismatch'], true)
            || ($flagUnbilled && $r['status'] === 'unlinked')));
    }

    /** @param list<int> $clientIds  @return array<int,array{flagged:int,unlinked:int,linked:int}> */
    public static function summaryByClient(array $clientIds): array
    {
        $out = [];
        $accounts = BarracudaAccount::query()->whereIn('client_id', $clientIds)->with(['products', 'reports' => fn ($q) => $q->where('report', 'ValueReport')])->get()->keyBy('client_id');
        foreach (Client::query()->whereIn('id', $clientIds)->get(['id', 'business_name', 'halopsa_reference']) as $client) {
            $rows = self::rowsFor($client, $accounts->get($client->id), true);
            $out[$client->id] = [
                'flagged' => self::flagged($rows),
                'unlinked' => count(array_filter($rows, fn ($r) => $r['status'] === 'unlinked')),
                'linked' => count(array_filter($rows, fn ($r) => $r['link'] !== null)),
            ];
        }

        return $out;
    }

    /**
     * The client's recurring invoices with lines for the picker; $product's hint marks suggested lines.
     *
     * @return list<array{id:int,name:string,contract_ref:string,lines:list<array{id:int,label:string,quantity:?int,inactive:bool,suggested:bool}>}>
     */
    public function pickerFor(Client $client, ?string $product = null): array
    {
        $hint = $product ? strtolower(app(BarracudaProductTypes::class)->hint($product)) : '';
        $out = [];
        foreach ($this->ownInvoices($client) as $invoice) {
            $lines = [];
            foreach ((array) $invoice['lines'] as $raw) {
                if ($l = M365Billing::line($raw)) {
                    $l['suggested'] = $hint !== '' && str_contains(strtolower($l['label']), $hint);
                    $lines[] = $l;
                }
            }
            usort($lines, fn ($a, $b) => [$b['suggested'], $a['label']] <=> [$a['suggested'], $b['label']]);
            $out[] = ['id' => (int) $invoice['id'], 'name' => (string) $invoice['name'], 'contract_ref' => (string) ($invoice['contract_ref'] ?? ''), 'lines' => $lines];
        }

        return $out;
    }

    /**
     * Link a product of the client to a recurring invoice line. Both ids are checked against the client's OWN recurring
     * invoices in HaloPSA, never trusted from the browser.
     *
     * @throws ValidationException
     */
    public function link(Client $client, string $product, int $invoiceId, int $lineId): BarracudaBillingLink
    {
        $product = $this->productCode($product);
        $hasProduct = BarracudaProduct::query()->visible()->where('product', $product)
            ->whereIn('barracuda_account_id', BarracudaAccount::query()->where('client_id', $client->id)->select('id'))->exists();
        if (! $hasProduct) {
            throw ValidationException::withMessages(['product' => 'That product does not belong to this client.']);
        }
        if ($problem = self::haloProblem($client)) {
            throw ValidationException::withMessages(['recurring_invoice_id' => $problem]);
        }

        foreach ($this->pickerFor($client) as $invoice) {
            if ($invoice['id'] !== $invoiceId) {
                continue;
            }
            foreach ($invoice['lines'] as $line) {
                if ($line['id'] === $lineId) {
                    return BarracudaBillingLink::query()->updateOrCreate(['client_id' => $client->id, 'product' => $product], [
                        'halo_recurring_invoice_id' => $invoiceId,
                        'halo_recurring_invoice_name' => mb_substr($invoice['name'].($invoice['contract_ref'] !== '' ? ' - '.$invoice['contract_ref'] : ''), 0, 255),
                        'halo_line_id' => $lineId,
                        'halo_line_label' => mb_substr($line['label'], 0, 255),
                        'line_inactive' => $line['inactive'],
                        'billed_quantity' => $line['quantity'],
                        'billed_synced_at' => now(),
                        'billing_error' => null,
                    ]);
                }
            }
        }

        throw ValidationException::withMessages(['recurring_invoice_id' => 'That recurring invoice line does not belong to this client in HaloPSA.']);
    }

    /** Re-read every linked line of the client. @return int links updated */
    public function refreshClient(Client $client): int
    {
        $links = BarracudaBillingLink::query()->where('client_id', $client->id)->get();
        if ($links->isEmpty()) {
            return 0;
        }
        if ($problem = self::haloProblem($client)) {
            $links->each->update(['billing_error' => mb_substr($problem, 0, 500)]);

            return 0;
        }

        $lines = [];
        foreach ($this->ownInvoices($client) as $invoice) {
            foreach ((array) $invoice['lines'] as $raw) {
                if ($l = M365Billing::line($raw)) {
                    $lines[(int) $invoice['id']][$l['id']] = $l;
                }
            }
        }

        $n = 0;
        foreach ($links as $link) {
            $line = $lines[(int) $link->halo_recurring_invoice_id][(int) $link->halo_line_id] ?? null;
            if ($line === null) {
                $link->update(['billing_error' => 'The linked recurring invoice line was not found in HaloPSA any more.', 'billed_quantity' => null]);
                continue;
            }
            $link->update(['billed_quantity' => $line['quantity'], 'line_inactive' => $line['inactive'], 'billed_synced_at' => now(), 'billing_error' => null, 'halo_line_label' => mb_substr($line['label'], 0, 255)]);
            $n++;
        }

        return $n;
    }

    public function refreshAllQuietly(?Client $only = null): void
    {
        $ids = BarracudaBillingLink::query()->when($only, fn ($q) => $q->where('client_id', $only->id))->distinct()->pluck('client_id');
        foreach (Client::query()->whereIn('id', $ids)->get() as $client) {
            try {
                $this->refreshClient($client);
            } catch (Throwable $e) {
                BarracudaBillingLink::query()->where('client_id', $client->id)->update(['billing_error' => mb_substr(SyncErrorSanitizer::describe($e), 0, 500)]);
            }
        }
    }

    /**
     * Write the reported user / mailbox count to the linked HaloPSA line (staff action, confirmed). Only possible when
     * the report carries such a count.
     *
     * @throws ValidationException
     */
    public function pushQuantity(BarracudaBillingLink $link): int
    {
        $client = $link->client()->firstOrFail();
        if ($problem = self::haloProblem($client)) {
            throw ValidationException::withMessages(['push' => $problem]);
        }

        $row = collect(self::rowsFor($client))->firstWhere('product', $link->product);
        $quantity = $row['reported'] ?? null;
        if ($quantity === null) {
            throw ValidationException::withMessages(['push' => 'Barracuda reports no user or mailbox count for this client, so there is no quantity to send.']);
        }

        $ownIds = array_map(fn ($i) => (int) $i['id'], $this->ownInvoices($client));
        if (! in_array((int) $link->halo_recurring_invoice_id, $ownIds, true)) {
            throw ValidationException::withMessages(['push' => 'The linked recurring invoice no longer belongs to this client in HaloPSA.']);
        }

        $halo = $this->halo();
        $raw = null;
        foreach ($halo->getRecurringInvoiceLines((int) $link->halo_recurring_invoice_id) as $r) {
            if ((int) ($r['id'] ?? 0) === (int) $link->halo_line_id) {
                $raw = $r;
                break;
            }
        }
        if ($raw === null) {
            throw ValidationException::withMessages(['push' => 'The linked recurring invoice line was not found in HaloPSA.']);
        }

        $halo->updateRecurringInvoiceLine((int) $link->halo_recurring_invoice_id, (int) $link->halo_line_id, array_merge($raw, ['qty_order' => $quantity]));
        $link->update(['billed_quantity' => $quantity, 'billed_synced_at' => now(), 'last_pushed_at' => now(), 'billing_error' => null]);

        return $quantity;
    }

    public function productCode(string $product): string
    {
        if (! preg_match('/^[A-Za-z0-9_]{1,40}$/', $product)) {
            throw ValidationException::withMessages(['product' => 'Unknown product.']);
        }

        return $product;
    }

    /** Only rows HaloPSA reports as this client's own (a missing client_id never counts as a match). */
    private function ownInvoices(Client $client): array
    {
        $ref = (int) $client->halopsa_reference;

        return array_values(array_filter(
            $this->halo()->listClientRecurringInvoices($ref, null, true),
            fn ($invoice) => isset($invoice['client_id']) && (int) $invoice['client_id'] === $ref && $ref > 0
        ));
    }

    private function halo(): HaloPsaClient
    {
        return app(HaloPsaClient::class);
    }
}
