<?php

namespace App\Services\Microsoft\Licensing;

use App\Models\Client;
use App\Models\M365BillingLink;
use App\Models\M365Subscription;
use App\Services\Halo\HaloPsaClient;
use App\Support\SyncErrorSanitizer;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Staff-only comparison of what Microsoft licenses (purchased and assigned) with what HaloPSA bills.
 * A subscription (client + SKU) is linked to ONE recurring invoice line; the line's quantity (qty_order, the field the
 * Vocus billing sync writes) is read into m365_billing_links.billed_quantity and compared. Pushing the purchased
 * quantity to Halo is a separate, explicit staff action (push()).
 */
class M365Billing
{
    /**
     * @return array{status:'unlinked'|'unknown'|'match'|'mismatch',billed:?int,purchased:int,assigned:int,delta:?int,assigned_over_billed:bool,error:?string}
     */
    public static function compare(M365Subscription $sub, ?M365BillingLink $link): array
    {
        $base = ['billed' => null, 'purchased' => $sub->total(), 'assigned' => $sub->assigned(), 'delta' => null, 'assigned_over_billed' => false, 'error' => $link?->billing_error];
        if ($link === null) {
            return ['status' => 'unlinked'] + $base;
        }
        if ($link->billed_quantity === null) {
            return ['status' => 'unknown'] + $base;
        }

        $billed = (int) $link->billed_quantity;

        return [
            'status' => $billed === $sub->total() ? 'match' : 'mismatch',
            'billed' => $billed,
            'delta' => $sub->total() - $billed,
            'assigned_over_billed' => $sub->assigned() > $billed,
        ] + $base;
    }

    public static function haloProblem(?Client $client = null): ?string
    {
        if ($problem = HaloPsaClient::configurationProblem()) {
            return $problem;
        }
        if ($client !== null && ! $client->halopsa_reference) {
            return 'This client is not linked to HaloPSA yet.';
        }

        return null;
    }

    /**
     * The client's recurring invoices with their lines, for the picker.
     *
     * @return list<array{id:int,name:string,contract_ref:string,lines:list<array{id:int,label:string,quantity:?int,inactive:bool}>}>
     */
    public function pickerFor(Client $client): array
    {
        $out = [];
        foreach ($this->ownInvoices($client) as $invoice) {
            $lines = [];
            foreach ((array) $invoice['lines'] as $raw) {
                if ($l = self::line($raw)) {
                    $lines[] = $l;
                }
            }
            $out[] = ['id' => $invoice['id'], 'name' => $invoice['name'], 'contract_ref' => $invoice['contract_ref'], 'lines' => $lines];
        }

        return $out;
    }

    /**
     * Link a subscription of the client to a recurring invoice line. Both ids are checked against the client's own
     * recurring invoices in HaloPSA (never trusted from the browser); names are read from Halo.
     *
     * @throws ValidationException
     */
    public function link(Client $client, string $skuId, int $invoiceId, int $lineId): M365BillingLink
    {
        if (! M365Subscription::query()->where('client_id', $client->id)->where('sku_id', $skuId)->exists()) {
            throw ValidationException::withMessages(['sku' => 'That licence package does not belong to this client.']);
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
                    return M365BillingLink::query()->updateOrCreate(['client_id' => $client->id, 'sku_id' => $skuId], [
                        'halo_recurring_invoice_id' => $invoiceId,
                        'halo_recurring_invoice_name' => mb_substr($invoice['name'].($invoice['contract_ref'] !== '' ? ' - '.$invoice['contract_ref'] : ''), 0, 255),
                        'halo_line_id' => $lineId,
                        'halo_line_label' => mb_substr($line['label'], 0, 255),
                        'billed_quantity' => $line['quantity'],
                        'billed_synced_at' => now(),
                        'billing_error' => null,
                    ]);
                }
            }
        }

        throw ValidationException::withMessages(['recurring_invoice_id' => 'That recurring invoice line does not belong to this client in HaloPSA.']);
    }

    /** Re-read the billed quantity of every linked line of the client. Returns the number of links updated. */
    public function refreshClient(Client $client): int
    {
        $links = M365BillingLink::query()->where('client_id', $client->id)->get();
        if ($links->isEmpty()) {
            return 0;
        }
        if ($problem = self::haloProblem($client)) {
            $links->each->update(['billing_error' => mb_substr($problem, 0, 500)]);

            return 0;
        }

        $invoices = [];
        foreach ($this->ownInvoices($client) as $invoice) {
            foreach ((array) $invoice['lines'] as $raw) {
                if ($l = self::line($raw)) {
                    $invoices[$invoice['id']][$l['id']] = $l;
                }
            }
        }

        $n = 0;
        foreach ($links as $link) {
            $line = $invoices[(int) $link->halo_recurring_invoice_id][(int) $link->halo_line_id] ?? null;
            if ($line === null) {
                $link->update(['billing_error' => 'The linked recurring invoice line was not found in HaloPSA any more.', 'billed_quantity' => null]);
                continue;
            }
            $link->update(['billed_quantity' => $line['quantity'], 'billed_synced_at' => now(), 'billing_error' => null, 'halo_line_label' => mb_substr($line['label'], 0, 255)]);
            $n++;
        }

        return $n;
    }

    /** Refresh billed quantities for one client or all clients that have links; Halo problems are recorded, never thrown. */
    public function refreshAllQuietly(?Client $only = null): void
    {
        $ids = M365BillingLink::query()->when($only, fn ($q) => $q->where('client_id', $only->id))->distinct()->pluck('client_id');
        foreach (Client::query()->whereIn('id', $ids)->get() as $client) {
            try {
                $this->refreshClient($client);
            } catch (Throwable $e) {
                M365BillingLink::query()->where('client_id', $client->id)->update(['billing_error' => mb_substr(SyncErrorSanitizer::describe($e), 0, 500)]);
            }
        }
    }

    /**
     * Write the purchased quantity of the subscription to the linked HaloPSA recurring invoice line (staff action).
     * Only the line's quantity changes: the line as Halo returned it is sent back with qty_order replaced.
     *
     * @throws ValidationException
     */
    public function pushQuantity(M365BillingLink $link, M365Subscription $sub): int
    {
        $client = $link->client()->firstOrFail();
        if ($problem = self::haloProblem($client)) {
            throw ValidationException::withMessages(['push' => $problem]);
        }
        if ($sub->client_id !== $link->client_id || $sub->sku_id !== $link->sku_id) {
            throw ValidationException::withMessages(['push' => 'The link does not belong to this subscription.']);
        }

        // Re-confirm at push time that the invoice still belongs to this client in HaloPSA.
        $ownIds = array_map(fn ($i) => (int) $i['id'], $this->ownInvoices($client));
        if (! in_array((int) $link->halo_recurring_invoice_id, $ownIds, true)) {
            throw ValidationException::withMessages(['push' => 'The linked recurring invoice no longer belongs to this client in HaloPSA.']);
        }

        $quantity = $sub->total();
        $halo = $this->halo();
        $raw = null;
        foreach ($halo->getRecurringInvoiceLines((int) $link->halo_recurring_invoice_id) as $row) {
            if ((int) ($row['id'] ?? 0) === (int) $link->halo_line_id) {
                $raw = $row;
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

    /** @return array{id:int,label:string,quantity:?int,inactive:bool}|null */
    public static function line(mixed $raw): ?array
    {
        if (! is_array($raw) || ($id = (int) ($raw['id'] ?? 0)) <= 0) {
            return null;
        }
        $qty = $raw['qty_order'] ?? $raw['quantity'] ?? $raw['qty'] ?? null;
        $label = trim((string) ($raw['item_shortdescription'] ?? $raw['item_description'] ?? $raw['description'] ?? ''));

        return [
            'id' => $id,
            'label' => $label !== '' ? mb_substr($label, 0, 255) : 'Line #'.$id,
            'quantity' => is_numeric($qty) ? (int) round((float) $qty) : null,
            'inactive' => (bool) ($raw['isinactive'] ?? false),
        ];
    }

    /**
     * The client's recurring invoices with lines, keeping only rows HaloPSA reports as belonging to this client.
     * Defensive: never rely on Halo honouring the client_id filter alone (a missing client_id counts as not matching).
     */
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
