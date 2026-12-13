<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BarracudaProduct;
use App\Models\BarracudaProductType;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * JSON CRUD behind Settings > BarracudaONE > Products (<x-ui.mapping-table> in remote mode).
 *
 *   GET    /admin/settings/barracuda/products          list (q, page, per_page)
 *   POST   /admin/settings/barracuda/products          add a code
 *   PUT    /admin/settings/barracuda/products/{id}     edit (a body with only "enabled" is the row switch)
 *   DELETE /admin/settings/barracuda/products/{id}     only manual / discovered rows not seen on any account
 *
 * Routes sit in the Administrator-only admin group and need barracuda.manage. Writes are audited
 * (barracuda.product_type.created|updated|deleted). Saving a row marks it reviewed (clears the "New" flag).
 */
class BarracudaProductTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = max(5, min(100, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));
        $q = mb_strtolower(trim((string) $request->query('q', '')));

        $all = BarracudaProductType::query()->orderBy('sort_order')->orderBy('code')->get();
        $seen = $this->seen();
        $rows = $all->map(fn ($t) => $this->row($t, $seen))
            ->when($q !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', $r['cells'])), $q)))
            ->values();

        return response()->json([
            'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values(),
            'total' => $rows->count(),
            'page' => $page,
            'per_page' => $perPage,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:'.BarracudaProductType::CODE_PATTERN, Rule::unique('barracuda_product_types', 'code')],
        ] + $this->rules(false), $this->messages());

        $type = BarracudaProductType::query()->create([
            'code' => $data['code'],
            'name' => trim($data['name']),
            'category' => $this->nullable($data['category'] ?? null),
            'enabled' => (bool) ($data['enabled'] ?? true),
            'billing_hint' => $this->nullable($data['billing_hint'] ?? null),
            'notes' => $this->nullable($data['notes'] ?? null),
            'sort_order' => $data['sort_order'] ?? ((int) BarracudaProductType::query()->max('sort_order') + 10),
            'source' => BarracudaProductType::MANUAL,
            'reviewed_at' => now(),
        ]);
        $this->audit('created', $type, null, $this->snapshot($type));

        return response()->json(['row' => $this->row($type, $this->seen())], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = BarracudaProductType::query()->find($id);
        if (! $type) {
            return response()->json(['message' => 'That product no longer exists. Reload the list.'], 404);
        }

        $data = $request->validate($this->rules(true), $this->messages());
        $old = $this->snapshot($type);

        foreach (['name', 'category', 'billing_hint', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $type->{$field} = $field === 'name' ? trim((string) $data[$field]) : $this->nullable($data[$field]);
            }
        }
        if (array_key_exists('enabled', $data)) {
            $type->enabled = (bool) $data['enabled'];
        }
        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== null) {
            $type->sort_order = (int) $data['sort_order'];
        }
        $type->reviewed_at ??= now();
        $type->save();

        $this->audit('updated', $type, $old, $this->snapshot($type));

        return response()->json(['row' => $this->row($type, $this->seen())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $type = BarracudaProductType::query()->find($id);
        if (! $type) {
            return response()->json(['message' => 'That product no longer exists. Reload the list.'], 404);
        }

        if ($type->source === BarracudaProductType::SEEDED) {
            return response()->json(['message' => 'Built-in products cannot be deleted. Switch it off instead and it disappears from every list.'], 422);
        }
        $seen = $this->seen()[$type->code] ?? 0;
        if ($seen > 0) {
            return response()->json(['message' => "{$type->code} is currently seen on {$seen} ".($seen === 1 ? 'account' : 'accounts').' so it cannot be deleted. Switch it off instead.'], 422);
        }

        $old = $this->snapshot($type);
        $type->delete();
        $this->audit('deleted', $type, $old, null);

        return response()->json(['deleted' => true]);
    }

    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function rules(bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'min:1', 'max:120'],
            'category' => ['nullable', 'string', 'max:60'],
            'enabled' => ['sometimes', 'boolean'],
            'billing_hint' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['nullable', 'integer', 'between:0,9999'],
        ];
    }

    private function messages(): array
    {
        return [
            'code.regex' => 'The code may only contain capital letters, digits and underscores (up to 40), exactly as Barracuda returns it, for example EGD.',
            'code.unique' => 'That product code is already in the list.',
            'name.required' => 'Enter the name to show for this product.',
        ];
    }

    private function nullable(mixed $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** @return array<string,int> code => number of accounts that currently have the product (synced data, enabled or not) */
    private function seen(): array
    {
        return BarracudaProduct::query()->selectRaw('product, count(distinct barracuda_account_id) as n')->groupBy('product')->pluck('n', 'product')
            ->map(fn ($n) => (int) $n)->all();
    }

    private function snapshot(BarracudaProductType $t): array
    {
        return $t->only(['code', 'name', 'category', 'enabled', 'billing_hint', 'notes', 'sort_order', 'source']);
    }

    private function audit(string $what, BarracudaProductType $type, ?array $old, ?array $new): void
    {
        $extra = array_filter(['old_values' => $old, 'new_values' => $new], fn ($v) => $v !== null);
        AuditLogger::logSystem('barracuda.product_type.'.$what, "Barracuda product {$type->code} {$what}.", ['function' => 'barracuda-products', 'automated' => false], $extra);
    }

    /** @param array<string,int> $seen */
    private function row(BarracudaProductType $t, array $seen): array
    {
        $n = $seen[$t->code] ?? 0;
        $category = $t->category !== null && $t->category !== ''
            ? (string) (config('barracuda.categories.'.$t->category) ?? $t->category)
            : '-';

        return [
            'id' => (string) $t->id,
            'cells' => [
                'code' => $t->code,
                'name' => $t->name,
                'category' => $category,
                'enabled' => $t->enabled ? 'On' : 'Off',
                'billing_hint' => $t->billing_hint ?: '-',
                'seen' => $n === 0 ? '0 accounts' : $n.($n === 1 ? ' account' : ' accounts'),
            ],
            'values' => [
                'code' => $t->code, 'name' => $t->name, 'category' => (string) $t->category, 'enabled' => (bool) $t->enabled,
                'billing_hint' => (string) $t->billing_hint, 'notes' => (string) $t->notes, 'sort_order' => (string) $t->sort_order,
            ],
            'flags' => $t->isNew() ? [['text' => 'New', 'variant' => 'warning']] : [],
            'off' => ! $t->enabled,
        ];
    }
}
