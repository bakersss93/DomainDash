<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\M365BillingLink;
use App\Models\M365Subscription;
use App\Models\SyncRun;
use App\Services\AuditLogger;
use App\Services\Microsoft\Licensing\LicensingAuth;
use App\Services\Microsoft\Licensing\M365Billing;
use App\Services\Microsoft\Licensing\M365Overview;
use App\Services\Microsoft\Partner\PartnerSettings;
use App\Services\Sync\SyncDispatcher;
use App\Support\SyncErrorSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Staff view of Microsoft 365 licensing (Services > Microsoft 365): list, client detail, sync actions and the
 * HaloPSA billing comparison (m365.billing, staff only). Routes: role Administrator|Technician + m365.view.
 */
class M365Controller extends Controller
{
    public function index(Request $request)
    {
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $onlyWarnings = $request->query('filter') === 'warnings';
        $rows = M365Overview::rows($q, $onlyWarnings);
        $canBilling = $request->user()->can('m365.billing');

        $lastRun = SyncRun::query()->where('provider', \App\Jobs\SyncM365LicensingJob::PROVIDER)->whereNull('client_id')->latest('id')->first();

        return view('admin.m365.index', [
            'rows' => $rows,
            'q' => $q,
            'onlyWarnings' => $onlyWarnings,
            'canBilling' => $canBilling,
            'billingTotals' => $canBilling ? [
                'mismatches' => $rows->sum(fn ($r) => $r['billing']['mismatches']),
                'clients' => $rows->filter(fn ($r) => $r['billing']['mismatches'] > 0)->count(),
                'unlinked' => $rows->sum(fn ($r) => $r['billing']['unlinked']),
            ] : null,
            'authorised' => LicensingAuth::isAuthorised(),
            'lastRun' => $lastRun,
        ]);
    }

    public function show(Request $request, Client $client)
    {
        abort_if(trim((string) $client->microsoft_tenant_id) === '', 404);

        $canBilling = $request->user()->can('m365.billing');
        $search = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $filter = in_array($request->query('filter'), ['disabled', 'multiple'], true) ? $request->query('filter') : '';

        return view('admin.m365.show', [
            'client' => $client,
            'data' => M365Overview::client($client, $canBilling, $search, $filter),
            'q' => $search,
            'filter' => $filter,
            'canBilling' => $canBilling,
            'haloProblem' => $canBilling ? M365Billing::haloProblem($client) : null,
            'authorised' => LicensingAuth::isAuthorised(),
        ]);
    }

    public function sync(Request $request, SyncDispatcher $dispatcher)
    {
        return $this->queueSync($request, $dispatcher, null, $this->returnTo($request, route('admin.m365.index')));
    }

    /** Buttons on Settings > Microsoft Partner > Licensing send return=settings so the admin stays on that tab. */
    private function returnTo(Request $request, string $default): string
    {
        return $request->input('return') === 'settings'
            ? route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing'])
            : $default;
    }

    public function syncClient(Request $request, Client $client, SyncDispatcher $dispatcher)
    {
        abort_if(trim((string) $client->microsoft_tenant_id) === '', 404);

        return $this->queueSync($request, $dispatcher, $client, $this->returnTo($request, route('admin.m365.show', $client)));
    }

    private function queueSync(Request $request, SyncDispatcher $dispatcher, ?Client $client, string $back)
    {
        if (! PartnerSettings::configured() || ! LicensingAuth::isAuthorised()) {
            return redirect($back)->with('error', 'Microsoft 365 licensing is not authorised yet. An administrator can do this in Settings > Microsoft Partner > Licensing.');
        }

        $dispatcher->refreshM365Licences($client?->id, $request->user()?->id);
        AuditLogger::logSystem('m365.sync.requested', $client ? "Microsoft 365 licence sync requested for {$client->business_name}." : 'Microsoft 365 licence sync requested for all clients.', ['function' => 'm365-sync', 'automated' => false, 'client_id' => $client?->id]);

        return redirect($back)->with('status', 'Sync queued. The data updates when the queue worker finishes (reload to see it).');
    }

    // ----- HaloPSA billing comparison (m365.billing) ---------------------------------------------------------

    /** Recurring invoices of the client with their lines, for the picker. */
    public function haloLines(Client $client, M365Billing $billing): JsonResponse
    {
        if ($problem = M365Billing::haloProblem($client)) {
            return response()->json(['error' => $problem], 422);
        }
        try {
            return response()->json(['invoices' => $billing->pickerFor($client)]);
        } catch (\Throwable $e) {
            return response()->json(['error' => SyncErrorSanitizer::describe($e)], 422);
        }
    }

    public function link(Request $request, Client $client, string $sku, M365Billing $billing): JsonResponse
    {
        $data = $request->validate(['recurring_invoice_id' => 'required|integer|min:1', 'line_id' => 'required|integer|min:1']);
        $sku = $this->sku($sku);

        try {
            $link = $billing->link($client, $sku, (int) $data['recurring_invoice_id'], (int) $data['line_id']);
        } catch (ValidationException $e) {
            return response()->json(['error' => collect($e->errors())->flatten()->first()], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => SyncErrorSanitizer::describe($e)], 422);
        }

        AuditLogger::logSystem('m365.billing.linked', "Microsoft 365 package linked to a HaloPSA recurring invoice line for {$client->business_name}.", ['service' => 'halo', 'function' => 'm365-billing', 'client_id' => $client->id], [
            'new_values' => ['sku_id' => $sku, 'halo_recurring_invoice_id' => $link->halo_recurring_invoice_id, 'halo_line_id' => $link->halo_line_id],
        ]);

        return response()->json(['linked' => true, 'billed_quantity' => $link->billed_quantity]);
    }

    public function unlink(Client $client, string $sku)
    {
        $sku = $this->sku($sku);
        M365BillingLink::query()->where('client_id', $client->id)->where('sku_id', $sku)->delete();
        AuditLogger::logSystem('m365.billing.unlinked', "Microsoft 365 package unlinked from HaloPSA for {$client->business_name}.", ['service' => 'halo', 'function' => 'm365-billing', 'client_id' => $client->id], [
            'new_values' => ['sku_id' => $sku],
        ]);

        return redirect()->route('admin.m365.show', $client)->with('status', 'Billing link removed.');
    }

    public function refreshBilling(Client $client, M365Billing $billing)
    {
        try {
            $n = $billing->refreshClient($client);
        } catch (\Throwable $e) {
            return redirect()->route('admin.m365.show', $client)->with('error', 'HaloPSA could not be read: '.SyncErrorSanitizer::describe($e));
        }

        return redirect()->route('admin.m365.show', $client)->with('status', "Billed quantities refreshed from HaloPSA ({$n} linked).");
    }

    /** Explicit, confirmed write of the purchased quantity to the linked Halo line. */
    public function push(Request $request, Client $client, string $sku, M365Billing $billing)
    {
        $sku = $this->sku($sku);
        $request->validate(['confirm' => 'accepted']);

        $link = M365BillingLink::query()->where('client_id', $client->id)->where('sku_id', $sku)->firstOrFail();
        $sub = M365Subscription::query()->where('client_id', $client->id)->where('sku_id', $sku)->firstOrFail();
        $old = $link->billed_quantity;

        try {
            $quantity = $billing->pushQuantity($link, $sub);
        } catch (ValidationException $e) {
            return redirect()->route('admin.m365.show', $client)->with('error', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            return redirect()->route('admin.m365.show', $client)->with('error', 'HaloPSA was not updated: '.SyncErrorSanitizer::describe($e));
        }

        AuditLogger::logSystem('m365.billing.pushed', "Microsoft 365 quantity pushed to HaloPSA for {$client->business_name}.", ['service' => 'halo', 'function' => 'm365-billing', 'client_id' => $client->id], [
            'old_values' => ['billed_quantity' => $old],
            'new_values' => ['sku_id' => $sku, 'quantity' => $quantity, 'halo_recurring_invoice_id' => $link->halo_recurring_invoice_id, 'halo_line_id' => $link->halo_line_id],
        ]);

        return redirect()->route('admin.m365.show', $client)->with('status', "HaloPSA line updated to {$quantity}.");
    }

    private function sku(string $sku): string
    {
        abort_unless(PartnerSettings::isGuid($sku), 404);

        return strtolower($sku);
    }
}
