<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BarracudaAccount;
use App\Models\BarracudaBillingLink;
use App\Models\Client;
use App\Models\SyncRun;
use App\Services\AuditLogger;
use App\Services\Barracuda\BarracudaBilling;
use App\Services\Barracuda\BarracudaTabs;
use App\Services\Barracuda\BarracudaOverview;
use App\Services\Barracuda\BarracudaSettings;
use App\Services\Sync\SyncDispatcher;
use App\Support\SyncErrorSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Staff view of Barracuda (Services > Barracuda): list, client detail, sync actions and the HaloPSA billing comparison
 * (barracuda.billing, staff only). Routes: role Administrator|Technician + barracuda.view.
 */
class BarracudaController extends Controller
{
    public function index(Request $request)
    {
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $canBilling = $request->user()->can('barracuda.billing');
        $rows = BarracudaOverview::rows($q, $canBilling);

        return view('admin.barracuda.index', [
            'rows' => $rows,
            'q' => $q,
            'canBilling' => $canBilling,
            'billingTotals' => $canBilling ? [
                'flagged' => $rows->sum(fn ($r) => $r['billing']['flagged'] ?? 0),
                'clients' => $rows->filter(fn ($r) => ($r['billing']['flagged'] ?? 0) > 0)->count(),
                'unlinked' => $rows->sum(fn ($r) => $r['billing']['unlinked'] ?? 0),
            ] : null,
            'configured' => BarracudaSettings::configured(),
            'lastRun' => SyncRun::query()->where('provider', \App\Jobs\SyncBarracudaJob::PROVIDER)->whereNull('client_id')->latest('id')->first(),
        ]);
    }

    public function show(Request $request, Client $client)
    {
        $account = BarracudaAccount::query()->where('client_id', $client->id)->first();
        abort_if($account === null, 404);

        $canBilling = $request->user()->can('barracuda.billing');
        $data = BarracudaOverview::client($client, (string) $request->query('severity', ''), (string) $request->query('range', '30d'));
        $tabs = BarracudaTabs::available($data, ['billing' => $canBilling, 'requests' => true]);

        return view('admin.barracuda.show', [
            'client' => $client,
            'data' => $data,
            'tabs' => $tabs,
            'tab' => BarracudaTabs::current($request->query('tab'), $tabs),
            'backupTotals' => \App\Services\Barracuda\BackupTotals::forAccount($account),
            'canBilling' => $canBilling,
            'billingRows' => $canBilling ? BarracudaBilling::rowsFor($client) : [],
            'haloProblem' => $canBilling ? BarracudaBilling::haloProblem($client) : null,
            'portalUrl' => BarracudaSettings::portalUrl(),
        ]);
    }

    public function sync(Request $request, SyncDispatcher $dispatcher)
    {
        return $this->queueSync($request, $dispatcher, null, route('admin.barracuda.index'));
    }

    public function syncClient(Request $request, Client $client, SyncDispatcher $dispatcher)
    {
        abort_unless(BarracudaAccount::query()->where('client_id', $client->id)->exists(), 404);

        return $this->queueSync($request, $dispatcher, $client, route('admin.barracuda.show', $client));
    }

    private function queueSync(Request $request, SyncDispatcher $dispatcher, ?Client $client, string $back)
    {
        if (! BarracudaSettings::configured()) {
            return redirect($back)->with('error', 'The Barracuda connection is not configured yet. An administrator can do this in Settings > BarracudaONE.');
        }

        $dispatcher->refreshBarracuda($client?->id, $request->user()?->id);
        AuditLogger::logSystem('barracuda.sync.requested', $client ? "Barracuda sync requested for {$client->business_name}." : 'Barracuda sync requested for all clients.', ['function' => 'barracuda-sync', 'automated' => false, 'client_id' => $client?->id]);

        return redirect($back)->with('status', 'Sync queued. The data updates when the queue worker finishes (reload to see it).');
    }

    // ----- HaloPSA billing comparison (barracuda.billing) ----------------------------------------------------

    public function haloLines(Request $request, Client $client, string $product, BarracudaBilling $billing): JsonResponse
    {
        $product = $billing->productCode($product);
        if ($problem = BarracudaBilling::haloProblem($client)) {
            return response()->json(['error' => $problem], 422);
        }
        try {
            return response()->json(['invoices' => $billing->pickerFor($client, $product)]);
        } catch (\Throwable $e) {
            return response()->json(['error' => SyncErrorSanitizer::describe($e)], 422);
        }
    }

    public function link(Request $request, Client $client, string $product, BarracudaBilling $billing): JsonResponse
    {
        $data = $request->validate(['recurring_invoice_id' => 'required|integer|min:1', 'line_id' => 'required|integer|min:1']);

        try {
            $link = $billing->link($client, $product, (int) $data['recurring_invoice_id'], (int) $data['line_id']);
        } catch (ValidationException $e) {
            return response()->json(['error' => collect($e->errors())->flatten()->first()], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => SyncErrorSanitizer::describe($e)], 422);
        }

        AuditLogger::logSystem('barracuda.billing.linked', "Barracuda product linked to a HaloPSA recurring invoice line for {$client->business_name}.", ['service' => 'halo', 'function' => 'barracuda-billing', 'client_id' => $client->id], [
            'new_values' => ['product' => $link->product, 'halo_recurring_invoice_id' => $link->halo_recurring_invoice_id, 'halo_line_id' => $link->halo_line_id],
        ]);

        return response()->json(['linked' => true, 'billed_quantity' => $link->billed_quantity]);
    }

    public function unlink(Client $client, string $product, BarracudaBilling $billing)
    {
        $product = $billing->productCode($product);
        BarracudaBillingLink::query()->where('client_id', $client->id)->where('product', $product)->delete();
        AuditLogger::logSystem('barracuda.billing.unlinked', "Barracuda product unlinked from HaloPSA for {$client->business_name}.", ['service' => 'halo', 'function' => 'barracuda-billing', 'client_id' => $client->id], [
            'new_values' => ['product' => $product],
        ]);

        return redirect()->route('admin.barracuda.show', $client)->with('status', 'Billing link removed.');
    }

    public function refreshBilling(Client $client, BarracudaBilling $billing)
    {
        try {
            $n = $billing->refreshClient($client);
        } catch (\Throwable $e) {
            return redirect()->route('admin.barracuda.show', $client)->with('error', 'HaloPSA could not be read: '.SyncErrorSanitizer::describe($e));
        }

        return redirect()->route('admin.barracuda.show', $client)->with('status', "Billing lines refreshed from HaloPSA ({$n} linked).");
    }

    /** Explicit, confirmed write of the reported user count to the linked Halo line (only when Barracuda reports one). */
    public function push(Request $request, Client $client, string $product, BarracudaBilling $billing)
    {
        $product = $billing->productCode($product);
        $request->validate(['confirm' => 'accepted']);

        $link = BarracudaBillingLink::query()->where('client_id', $client->id)->where('product', $product)->firstOrFail();
        $old = $link->billed_quantity;

        try {
            $quantity = $billing->pushQuantity($link);
        } catch (ValidationException $e) {
            return redirect()->route('admin.barracuda.show', $client)->with('error', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            return redirect()->route('admin.barracuda.show', $client)->with('error', 'HaloPSA was not updated: '.SyncErrorSanitizer::describe($e));
        }

        AuditLogger::logSystem('barracuda.billing.pushed', "Barracuda quantity pushed to HaloPSA for {$client->business_name}.", ['service' => 'halo', 'function' => 'barracuda-billing', 'client_id' => $client->id], [
            'old_values' => ['billed_quantity' => $old],
            'new_values' => ['product' => $product, 'quantity' => $quantity, 'halo_recurring_invoice_id' => $link->halo_recurring_invoice_id, 'halo_line_id' => $link->halo_line_id],
        ]);

        return redirect()->route('admin.barracuda.show', $client)->with('status', "HaloPSA line updated to {$quantity}.");
    }
}
