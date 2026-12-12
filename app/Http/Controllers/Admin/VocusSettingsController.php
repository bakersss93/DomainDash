<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\VocusPlan;
use App\Services\AuditLogger;
use App\Services\Vocus\VocusOptions;
use App\Services\Vocus\VocusPlanHaloLink;
use App\Services\Vocus\VocusPlanSheetImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * JSON endpoints behind the Settings -> Vocus modals (PPPoE realms, service scopes, plans).
 * Routes live in the Administrator-only admin group, like the rest of Settings; every write is audited.
 */
class VocusSettingsController extends Controller
{
    // ----- realms --------------------------------------------------------------------------

    public function updateRealms(Request $request): JsonResponse
    {
        $request->validate(['realms' => 'present|array|max:' . VocusOptions::MAX_REALMS, 'realms.*' => 'nullable']);

        $raw = array_values(array_filter((array) $request->input('realms'), fn ($r) => ! (is_string($r) && trim($r) === '')));
        [$realms, $errors] = VocusOptions::validateRealms($raw);

        if ($errors !== []) {
            return response()->json(['message' => $errors[0], 'errors' => ['realms' => $errors]], 422);
        }

        $this->saveSetting('realms', $realms);
        AuditLogger::logSystem('vocus.realms.update', 'Vocus PPPoE realms updated.', ['service' => 'vocus', 'function' => 'settings-realms'], ['new_values' => ['realms' => $realms]]);

        return response()->json(['realms' => $realms]);
    }

    // ----- scopes --------------------------------------------------------------------------

    public function updateScopes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scopes'   => 'required|array|min:1',
            'scopes.*' => ['string', Rule::in(array_keys(VocusOptions::SCOPES))],
        ], ['scopes.required' => 'Enable at least one service scope.', 'scopes.min' => 'Enable at least one service scope.']);

        $scopes = array_values(array_filter(array_keys(VocusOptions::SCOPES), fn ($s) => in_array($s, $data['scopes'], true)));

        $this->saveSetting('scopes', $scopes);
        AuditLogger::logSystem('vocus.scopes.update', 'Vocus service scopes updated.', ['service' => 'vocus', 'function' => 'settings-scopes'], ['new_values' => ['scopes' => $scopes]]);

        return response()->json(['scopes' => $scopes]);
    }

    // ----- service records -------------------------------------------------------------------

    /** Transaction states that leave a record behind which may never have reached Vocus. */
    public const ATTENTION_STATES = ['FAILED', 'UNKNOWN', 'EXPIRED', 'WITHDRAWN'];

    /**
     * Remove a local internet service record (Settings > Vocus > Service records). Nothing is sent to Vocus: a live
     * service is not cancelled. The typed confirmation must match the service id; the deletion is audited.
     */
    public function destroyService(Request $request, \App\Models\InternetService $service)
    {
        $label = (string) ($service->vocus_service_id ?: '#' . $service->id);
        $request->validate(['confirm' => ['required', 'string', Rule::in([$label])]], [
            'confirm.in'       => 'Type the service ID exactly (' . $label . ') to remove the record.',
            'confirm.required' => 'Type the service ID to remove the record.',
        ]);

        $snapshot = $service->only(['id', 'vocus_service_id', 'directory_id', 'address_long', 'service_status', 'last_transaction_id',
            'last_transaction_state', 'last_fault_code', 'client_id', 'plan_id', 'halo_subscription_id', 'halo_recurring_line_id']);
        $service->delete(); // diagnostics cascade

        AuditLogger::logSystem('internet.record.delete', "Internet service record {$label} removed from DomainDash (not cancelled at Vocus).",
            ['service' => 'vocus', 'function' => 'settings-service-records'], ['old_values' => $snapshot]);

        $halo = $snapshot['halo_subscription_id'] || $snapshot['halo_recurring_line_id'];

        return redirect('/admin/settings/vocus?tab=records')->with('status', "Service record {$label} removed. Nothing was sent to Vocus."
            . ($halo ? ' Its HaloPSA subscription or invoice line was not touched; remove it in HaloPSA if needed.' : ''));
    }

    // ----- plans ---------------------------------------------------------------------------

    public function plans(): JsonResponse
    {
        return response()->json(['plans' => VocusPlan::orderBy('name')->get()->map->toFormArray()->values()]);
    }

    public function storePlan(Request $request): JsonResponse
    {
        $plan = VocusPlan::create($this->validatedPlan($request));
        AuditLogger::logSystem('vocus.plan.create', "Vocus plan {$plan->plan_id} created.", ['service' => 'vocus', 'function' => 'settings-plans'], ['new_values' => $plan->toFormArray()]);

        return response()->json(['plan' => $plan->toFormArray()], 201);
    }

    public function updatePlan(Request $request, VocusPlan $plan): JsonResponse
    {
        $old = $plan->toFormArray();
        $plan->update($this->validatedPlan($request, $plan));
        AuditLogger::logSystem('vocus.plan.update', "Vocus plan {$plan->plan_id} updated.", ['service' => 'vocus', 'function' => 'settings-plans'], ['old_values' => $old, 'new_values' => $plan->toFormArray()]);

        return response()->json(['plan' => $plan->toFormArray()]);
    }

    public function destroyPlan(VocusPlan $plan): JsonResponse
    {
        $old = $plan->toFormArray();
        $plan->delete(); // services keep their plan_id text and price snapshot (FK is nullOnDelete)
        AuditLogger::logSystem('vocus.plan.delete', "Vocus plan {$old['plan_id']} deleted.", ['service' => 'vocus', 'function' => 'settings-plans'], ['old_values' => $old]);

        return response()->json(['deleted' => true]);
    }

    /**
     * Bulk change for the selected plan rows: activate / deactivate, or set technology / mapping (blank = any).
     * One request, one transaction, one audit entry listing the plan ids and what each plan changed from.
     */
    public function bulkPlans(Request $request): JsonResponse
    {
        if ($request->has('changes')) {
            return $this->bulkMulti($request);
        }

        $data = $request->validate([
            'ids'      => 'required|array|min:1|max:500',
            'ids.*'    => ['integer', 'distinct', Rule::exists('vocus_plans', 'id')],
            'action'   => ['required', Rule::in(['activate', 'deactivate', 'set_technology', 'set_mapping', 'set_halo_item', 'unlink_halo_item', 'refresh_halo_prices'])],
            'value'    => 'nullable|string|max:40',
            'halo_item_id'   => 'nullable|integer|min:1',
            'halo_item_hint' => 'nullable|string|max:255',
        ], ['ids.*.exists' => 'One or more selected plans no longer exist. Reload the page and try again.']);

        $action = $data['action'];
        if (in_array($action, ['set_halo_item', 'unlink_halo_item', 'refresh_halo_prices'], true)) {
            return $this->bulkHalo($data);
        }
        $value  = ($data['value'] ?? '') !== '' ? $data['value'] : null;
        if ($action === 'set_technology' && $value !== null && ! in_array($value, VocusOptions::PLAN_TECHNOLOGIES, true)) {
            return response()->json(['message' => 'Choose a valid technology.', 'errors' => ['value' => ['Choose a valid technology.']]], 422);
        }
        if ($action === 'set_mapping' && $value !== null && ! array_key_exists($value, VocusOptions::PLAN_MAPPINGS)) {
            return response()->json(['message' => 'Choose a valid mapping.', 'errors' => ['value' => ['Choose a valid mapping.']]], 422);
        }

        $field = match ($action) {
            'activate', 'deactivate' => 'active',
            'set_technology'         => 'technology',
            'set_mapping'            => 'mapping',
        };
        $new = match ($action) {
            'activate'   => true,
            'deactivate' => false,
            default      => $value,
        };

        $changed = [];
        $plans = DB::transaction(function () use ($data, $field, $new, &$changed) {
            $plans = VocusPlan::whereIn('id', $data['ids'])->orderBy('name')->get();
            foreach ($plans as $plan) {
                if ($plan->{$field} !== $new) {
                    $changed[$plan->plan_id] = $plan->{$field};
                    $plan->update([$field => $new]);
                }
            }

            return $plans;
        });

        AuditLogger::logSystem('vocus.plan.bulk_update', 'Vocus plans bulk update (' . $action . '): ' . count($changed) . ' of ' . $plans->count() . ' plan(s) changed.', ['service' => 'vocus', 'function' => 'settings-plans'], [
            'old_values' => [$field => $changed],
            'new_values' => ['action' => $action, $field => $new, 'plan_ids' => array_keys($changed), 'selected_ids' => array_map('intval', $data['ids'])],
        ]);

        return response()->json(['changed' => count($changed), 'plans' => $plans->map->toFormArray()->values()]);
    }

    /**
     * "Edit selected": several fields at once. Only the keys present in `changes` are applied (ticked "Change" boxes):
     * name, technology, mapping (blank = any), active, halo_mode (link|unlink, with halo_item_id) and refresh_prices.
     * One transaction, one audit entry with old/new per plan per field; billing is re-queued when the item changes.
     */
    private function bulkMulti(Request $request): JsonResponse
    {
        $allowed = ['name', 'technology', 'mapping', 'active', 'halo_mode', 'halo_item_id', 'halo_item_hint', 'refresh_prices'];
        $data = $request->validate([
            'ids'      => 'required|array|min:1|max:500',
            'ids.*'    => ['integer', 'distinct', Rule::exists('vocus_plans', 'id')],
            'changes'  => 'required|array|min:1',
            'changes.name'       => 'sometimes|required|string|max:100',
            'changes.technology' => ['sometimes', 'nullable', Rule::in(VocusOptions::PLAN_TECHNOLOGIES)],
            'changes.mapping'    => ['sometimes', 'nullable', Rule::in(array_keys(VocusOptions::PLAN_MAPPINGS))],
            'changes.active'     => 'sometimes|boolean',
            'changes.halo_mode'  => ['sometimes', Rule::in(['link', 'unlink'])],
            'changes.halo_item_id'   => 'required_if:changes.halo_mode,link|nullable|integer|min:1',
            'changes.halo_item_hint' => 'nullable|string|max:255',
            'changes.refresh_prices' => 'sometimes|boolean',
        ], ['ids.*.exists' => 'One or more selected plans no longer exist. Reload the page and try again.', 'changes.required' => 'Tick at least one field to change.', 'changes.min' => 'Tick at least one field to change.']);

        $ch = $data['changes'] ?? [];
        $unknown = array_diff(array_keys((array) $request->input('changes')), $allowed);
        $ticked = array_intersect(['name', 'technology', 'mapping', 'active', 'halo_mode', 'refresh_prices'], array_keys($ch));
        if ($unknown || ! $ticked || (array_key_exists('refresh_prices', $ch) && ! $request->boolean('changes.refresh_prices') && count($ticked) === 1)) {
            return response()->json(['message' => 'Tick at least one field to change.', 'errors' => ['changes' => ['Tick at least one field to change.']]], 422);
        }
        if (isset($ch['name'])) {
            $ch['name'] = trim($ch['name']);
            if ($ch['name'] === '') {
                return response()->json(['message' => 'Enter a display name.', 'errors' => ['changes.name' => ['Enter a display name.']]], 422);
            }
        }
        if (($ch['halo_mode'] ?? null) !== null && ! \App\Support\Integrations\Integrations::enabled(\App\Support\Integrations\Integrations::HALO) && $ch['halo_mode'] === 'link') {
            return response()->json(['message' => 'HaloPSA is not enabled.'], 422);
        }

        $ids = array_map('intval', $data['ids']);
        $log = [];
        $itemChanged = false;
        try {
            $item = null;
            if (($ch['halo_mode'] ?? null) === 'link') {
                if ($problem = \App\Services\Halo\HaloPsaClient::configurationProblem()) {
                    return response()->json(['message' => $problem], 422);
                }
                $item = app(VocusPlanHaloLink::class)->resolve((int) $ch['halo_item_id'], $ch['halo_item_hint'] ?? null);
                if (! $item) {
                    return response()->json(['message' => 'That HaloPSA item was not found.'], 422);
                }
            }
            $wantRefresh = $request->boolean('changes.refresh_prices');
            if ($wantRefresh && ! $item && \App\Services\Halo\HaloPsaClient::configurationProblem()) {
                return response()->json(['message' => \App\Services\Halo\HaloPsaClient::configurationProblem()], 422);
            }

            $plans = DB::transaction(function () use ($ids, $ch, $item, $wantRefresh, &$log, &$itemChanged) {
                $plans = VocusPlan::whereIn('id', $ids)->orderBy('name')->get();
                $before = $plans->mapWithKeys(fn ($p) => [$p->id => $p->toFormArray()])->all();
                foreach ($plans as $plan) {
                    $attrs = [];
                    foreach (['name', 'technology', 'mapping'] as $f) {
                        if (array_key_exists($f, $ch)) {
                            $attrs[$f] = ($ch[$f] ?? '') !== '' ? $ch[$f] : null;
                        }
                    }
                    if (array_key_exists('active', $ch)) {
                        $attrs['active'] = filter_var($ch['active'], FILTER_VALIDATE_BOOLEAN);
                    }
                    if ($item) {
                        $attrs += VocusPlanHaloLink::attributesFor($item);
                    } elseif (($ch['halo_mode'] ?? null) === 'unlink') {
                        $attrs += ['halo_item_id' => null, 'halo_item_name' => null, 'halo_item_code' => null, 'halo_prices_synced_at' => null];
                    }
                    if ($attrs) {
                        $plan->update($attrs);
                    }
                }
                if ($wantRefresh && ! $item) {
                    app(VocusPlanHaloLink::class)->refresh($plans);
                }
                $fields = ['name', 'technology', 'mapping', 'active', 'halo_item_id', 'cost_price', 'sell_price'];
                foreach ($plans as $plan) {
                    $now = $plan->fresh()->toFormArray();
                    $diff = [];
                    foreach ($fields as $f) {
                        if (($before[$plan->id][$f] ?? null) !== ($now[$f] ?? null)) {
                            $diff[$f] = ['old' => $before[$plan->id][$f] ?? null, 'new' => $now[$f] ?? null];
                        }
                    }
                    if ($diff) {
                        $log[$plan->plan_id] = $diff;
                        $itemChanged = $itemChanged || isset($diff['halo_item_id']);
                    }
                }

                return $plans;
            });
        } catch (\App\Services\Integrations\IntegrationApiException $e) {
            $msg = \App\Support\SyncErrorSanitizer::describe($e);

            return response()->json(['message' => $msg, 'error' => $msg, 'help_url' => $msg === \App\Services\Halo\HaloPsaClient::ITEM_FORBIDDEN_MESSAGE ? \App\Support\Help\HelpHint::url(\App\Support\Help\HelpHint::HALO) : null], 422);
        }

        $fieldsTicked = array_values($ticked);
        AuditLogger::logSystem('vocus.plan.bulk_update', 'Vocus plans bulk edit (' . implode(', ', $fieldsTicked) . '): ' . count($log) . ' of ' . $plans->count() . ' plan(s) changed.', ['service' => 'vocus', 'function' => 'settings-plans'], [
            'old_values' => ['plans' => array_map(fn ($d) => array_map(fn ($x) => $x['old'], $d), $log)],
            'new_values' => ['fields' => $fieldsTicked, 'plan_ids' => array_keys($log), 'selected_ids' => $ids, 'plans' => array_map(fn ($d) => array_map(fn ($x) => $x['new'], $d), $log)],
        ]);

        if ($itemChanged) {
            \App\Jobs\RequeueVocusPlanBillingJob::dispatch($plans->filter(fn ($p) => isset($log[$p->plan_id]['halo_item_id']))->pluck('id')->all());
        }

        return response()->json(['changed' => count($log), 'plans' => $plans->fresh()->map->toFormArray()->values()]);
    }

    /** Bulk HaloPSA actions: link one item to every selected plan, unlink, or refresh prices from the linked items. */
    private function bulkHalo(array $data): JsonResponse
    {
        $action = $data['action'];
        if (! \App\Support\Integrations\Integrations::enabled(\App\Support\Integrations\Integrations::HALO) || \App\Services\Halo\HaloPsaClient::configurationProblem()) {
            if ($action !== 'unlink_halo_item') {
                return response()->json(['message' => \App\Services\Halo\HaloPsaClient::configurationProblem() ?: 'HaloPSA is not enabled.'], 422);
            }
        }
        $ids = array_map('intval', $data['ids']);
        $plans = VocusPlan::whereIn('id', $ids)->orderBy('name')->get();
        $changed = [];
        $summary = [];

        try {
            if ($action === 'set_halo_item') {
                if (empty($data['halo_item_id'])) {
                    return response()->json(['message' => 'Choose a HaloPSA item.', 'errors' => ['halo_item_id' => ['Choose a HaloPSA item.']]], 422);
                }
                $item = app(VocusPlanHaloLink::class)->resolve((int) $data['halo_item_id'], $data['halo_item_hint'] ?? null);
                if (! $item) {
                    return response()->json(['message' => 'That HaloPSA item was not found.'], 422);
                }
                DB::transaction(function () use ($plans, $item, &$changed) {
                    foreach ($plans as $plan) {
                        $changed[$plan->plan_id] = ['item' => $plan->halo_item_id, 'cost_price' => (string) $plan->cost_price, 'sell_price' => (string) $plan->sell_price];
                        $plan->update(VocusPlanHaloLink::attributesFor($item));
                    }
                });
                $summary = ['halo_item_id' => $item['id'], 'halo_item_name' => $item['name']];
            } elseif ($action === 'unlink_halo_item') {
                DB::transaction(function () use ($plans, &$changed) {
                    foreach ($plans->filter(fn ($p) => $p->halo_item_id) as $plan) {
                        $changed[$plan->plan_id] = ['item' => $plan->halo_item_id];
                        $plan->update(['halo_item_id' => null, 'halo_item_name' => null, 'halo_item_code' => null, 'halo_prices_synced_at' => null]);
                    }
                });
                $summary = ['halo_item_id' => null];
            } else {
                $r = app(VocusPlanHaloLink::class)->refresh($plans);
                $changed = $r['changes'];
                $summary = ['updated' => $r['updated'], 'unchanged' => $r['unchanged'], 'missing' => $r['missing']];
            }
        } catch (\App\Services\Integrations\IntegrationApiException $e) {
            $msg = \App\Support\SyncErrorSanitizer::describe($e);

            return response()->json(['message' => $msg, 'error' => $msg, 'help_url' => $msg === \App\Services\Halo\HaloPsaClient::ITEM_FORBIDDEN_MESSAGE ? \App\Support\Help\HelpHint::url(\App\Support\Help\HelpHint::HALO) : null], 422);
        }

        AuditLogger::logSystem('vocus.plan.bulk_update', 'Vocus plans bulk update (' . $action . '): ' . count($changed) . ' of ' . $plans->count() . ' plan(s) changed.', ['service' => 'vocus', 'function' => 'settings-plans'], [
            'old_values' => ['plans' => $changed],
            'new_values' => ['action' => $action, 'plan_ids' => array_keys($changed), 'selected_ids' => $ids] + $summary,
        ]);

        if ($changed && $action !== 'refresh_halo_prices') {
            \App\Jobs\RequeueVocusPlanBillingJob::dispatch($plans->filter(fn ($p) => isset($changed[$p->plan_id]))->pluck('id')->all());
        }

        return response()->json(['changed' => count($changed), 'plans' => $plans->fresh()->map->toFormArray()->values()] + (isset($summary['missing']) ? ['missing' => $summary['missing']] : []));
    }

    // ----- plan mapping, named tiers ---------------------------------------------------------

    /** Account mapping that decides which plans the order forms offer (Tagged or Default Map). */
    public function updateMapping(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_mapping' => ['required', Rule::in(array_keys(VocusOptions::PLAN_MAPPINGS))]]);

        $old = VocusOptions::planMapping();
        $this->saveSetting('plan_mapping', $data['plan_mapping']);
        AuditLogger::logSystem('vocus.plan_mapping.update', 'Vocus plan mapping set to ' . VocusOptions::PLAN_MAPPINGS[$data['plan_mapping']] . '.', ['service' => 'vocus', 'function' => 'settings-plan-mapping'], ['old_values' => ['plan_mapping' => $old], 'new_values' => ['plan_mapping' => $data['plan_mapping']]]);

        return response()->json(['plan_mapping' => $data['plan_mapping']]);
    }

    /** Download / upload Mbps of the named tiers (Home Fast ...). Both blank = unknown (the plan is never hidden by speed). */
    public function updateTiers(Request $request): JsonResponse
    {
        $names = array_keys(VocusOptions::namedTiers());
        $request->validate(['tiers' => 'required|array', 'tiers.*' => 'nullable|array']);

        $new = [];
        foreach ($names as $name) {
            $row = (array) ($request->input('tiers')[$name] ?? []);
            $d = $row['download'] ?? $row[0] ?? null;
            $u = $row['upload'] ?? $row[1] ?? null;
            $blank = fn ($v) => $v === null || trim((string) $v) === '';
            if ($blank($d) && $blank($u)) {
                $new[$name] = null;
                continue;
            }
            foreach ([$d, $u] as $v) {
                if ($blank($v) || ! ctype_digit(trim((string) $v)) || (int) $v < 1 || (int) $v > 10000) {
                    return response()->json(['message' => "Tier \"{$name}\": enter whole numbers from 1 to 10000 for both download and upload, or leave both blank."], 422);
                }
            }
            $new[$name] = [(int) $d, (int) $u];
        }

        $old = VocusOptions::namedTiers();
        $this->saveSetting('named_tiers', $new);
        AuditLogger::logSystem('vocus.named_tiers.update', 'Vocus named tier speeds updated.', ['service' => 'vocus', 'function' => 'settings-named-tiers'], ['old_values' => ['named_tiers' => $old], 'new_values' => ['named_tiers' => $new]]);

        return response()->json(['tiers' => $this->tiersForForm()]);
    }

    /** @return array<string,array{download:?int,upload:?int}> */
    private function tiersForForm(): array
    {
        return array_map(fn ($s) => ['download' => $s[0] ?? null, 'upload' => $s[1] ?? null], VocusOptions::namedTiers());
    }

    // ----- sheet import --------------------------------------------------------------------

    private const IMPORT_CACHE = 'vocus:plan-import:';

    /**
     * Step 1: parse an uploaded sheet (or re-use a parsed one by token) and report what would change. Nothing is
     * written. The parsed rows are kept in the cache for 30 minutes under a token for the apply step.
     */
    public function importPreview(Request $request): JsonResponse
    {
        $request->validate([
            'file'         => 'nullable|file|max:' . (int) (VocusPlanSheetImporter::MAX_BYTES / 1024) . '|extensions:xlsx,csv',
            'token'        => ['nullable', 'regex:/^[A-Za-z0-9]{32}$/'],
            'only_mapping' => 'nullable|boolean',
        ], ['file.max' => 'The sheet must be 2 MB or smaller.', 'file.extensions' => 'Upload an .xlsx or .csv file.']);

        $userId = $request->user()?->id;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            try {
                $parsed = VocusPlanSheetImporter::parseFile($file->getRealPath(), strtolower((string) $file->getClientOriginalExtension()));
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            if ($parsed['rows'] === []) {
                return response()->json(['message' => 'No plan rows were found under the header row.'] + ($parsed['warnings'] ? ['warnings' => $parsed['warnings']] : []), 422);
            }
            $token = Str::random(32);
            Cache::put(self::IMPORT_CACHE . $token, ['user' => $userId] + $parsed, now()->addMinutes(30));
        } else {
            $token  = (string) $request->input('token', '');
            $parsed = $token !== '' ? $this->importCache($token, $userId) : null;
            if (! $parsed) {
                return response()->json(['message' => 'Choose a sheet to upload (the previous preview has expired).'], 422);
            }
        }

        $only = $request->boolean('only_mapping', VocusOptions::planMapping() === 'DEFAULT_MAP') ? VocusOptions::planMapping() : null;
        $plan = VocusPlanSheetImporter::plan($parsed['rows'], $only);

        return response()->json([
            'token'        => $token,
            'total_rows'   => count($parsed['rows']),
            'only_mapping' => $only !== null,
            'mapping'      => VocusOptions::PLAN_MAPPINGS[VocusOptions::planMapping()],
            'counts'       => ['new' => count($plan['new']), 'updated' => count($plan['updated']), 'unchanged' => count($plan['unchanged']), 'skipped' => $plan['skipped']],
            'sample'       => ['new' => array_slice($plan['new'], 0, 8), 'updated' => array_slice($plan['updated'], 0, 8)],
            'warnings'     => $parsed['warnings'],
        ]);
    }

    /** Step 2: apply the previewed rows. Audit log carries counts only. */
    public function importApply(Request $request): JsonResponse
    {
        $request->validate(['token' => ['required', 'regex:/^[A-Za-z0-9]{32}$/'], 'only_mapping' => 'nullable|boolean']);

        $parsed = $this->importCache((string) $request->input('token'), $request->user()?->id);
        if (! $parsed) {
            return response()->json(['message' => 'The preview has expired. Upload the sheet again.'], 422);
        }

        $only   = $request->boolean('only_mapping') ? VocusOptions::planMapping() : null;
        $counts = DB::transaction(fn () => VocusPlanSheetImporter::apply($parsed['rows'], $only));
        Cache::forget(self::IMPORT_CACHE . $request->input('token'));

        AuditLogger::logSystem('vocus.plans.import', 'Vocus plan sheet imported.', ['service' => 'vocus', 'function' => 'settings-plans-import'], ['new_values' => $counts + ['only_mapping' => $only]]);

        return response()->json(['counts' => $counts, 'plans' => VocusPlan::orderBy('name')->get()->map->toFormArray()->values()]);
    }

    private function importCache(string $token, mixed $userId): ?array
    {
        $hit = Cache::get(self::IMPORT_CACHE . $token);

        return is_array($hit) && ($hit['user'] ?? null) === $userId && isset($hit['rows']) ? $hit : null;
    }

    private function validatedPlan(Request $request, ?VocusPlan $plan = null): array
    {
        $data = $request->validate([
            'plan_id'    => ['required', 'string', 'min:2', 'max:30', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('vocus_plans', 'plan_id')->ignore($plan?->id)],
            'name'       => 'required|string|max:100',
            'scopes'     => 'nullable|array',
            'scopes.*'   => ['string', Rule::in(array_keys(VocusOptions::SCOPES))],
            'speed_tier' => 'nullable|string|max:40',
            'technology' => ['nullable', Rule::in(VocusOptions::PLAN_TECHNOLOGIES)],
            'mapping'    => ['nullable', Rule::in(array_keys(VocusOptions::PLAN_MAPPINGS))],
            'download_mbps' => 'nullable|integer|min:1|max:10000',
            'upload_mbps'   => 'nullable|integer|min:1|max:10000',
            // A plan linked to a HaloPSA item takes both prices from Halo: whatever the browser sends is ignored.
            'cost_price' => [$plan?->halo_item_id ? 'nullable' : 'required', 'numeric', 'min:0', 'max:99999999', 'regex:/^\d+(\.\d{1,2})?$/'],
            'sell_price' => [$plan?->halo_item_id ? 'nullable' : 'required', 'numeric', 'min:0', 'max:99999999', 'regex:/^\d+(\.\d{1,2})?$/'],
            'active'     => 'nullable|boolean',
        ], [
            'download_mbps.*'  => 'Download Mbps must be a whole number from 1 to 10000.',
            'upload_mbps.*'    => 'Upload Mbps must be a whole number from 1 to 10000.',
            'plan_id.regex'    => 'The Plan ID may only contain letters, digits, dot, dash and underscore.',
            'cost_price.regex' => 'Prices are in AUD with at most 2 decimals.',
            'sell_price.regex' => 'Prices are in AUD with at most 2 decimals.',
        ]);

        $tier  = ($data['speed_tier'] ?? '') !== '' ? trim($data['speed_tier']) : null;
        $parsed = VocusOptions::speedsForTier($tier); // fills a blank speed from "100/20" text or a named tier (Home Fast)
        $down  = $data['download_mbps'] ?? $parsed[0] ?? null;
        $up    = $data['upload_mbps'] ?? $parsed[1] ?? null;

        return [
            'plan_id'    => $data['plan_id'],
            'name'       => trim($data['name']),
            'scopes'     => array_values(array_unique($data['scopes'] ?? [])) ?: null,
            'speed_tier' => $tier,
            // A request that omits technology / mapping keeps the stored value on update (null on create).
            'technology' => array_key_exists('technology', $data) || ! $plan ? ($data['technology'] ?? null) ?: null : $plan->technology,
            'mapping'    => array_key_exists('mapping', $data) || ! $plan ? ($data['mapping'] ?? null) ?: null : $plan->mapping,
            'download_mbps' => $down !== null ? (int) $down : null,
            'upload_mbps'   => $up !== null ? (int) $up : null,
            'cost_price' => $plan?->halo_item_id ? (string) $plan->cost_price : number_format((float) $data['cost_price'], 2, '.', ''),
            'sell_price' => $plan?->halo_item_id ? (string) $plan->sell_price : number_format((float) $data['sell_price'], 2, '.', ''),
            'active'     => $request->boolean('active', true),
        ];
    }

    private function saveSetting(string $key, mixed $value): void
    {
        $current = Setting::get('vocus', []);
        $current = is_array($current) ? $current : [];
        $current[$key] = $value;
        Setting::put('vocus', $current);
    }
}
