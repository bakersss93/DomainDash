<?php

namespace App\Services\Saml;

use App\Models\SamlConnection;
use App\Models\SamlLoginDiagnostic;

/**
 * Staff-only record of what Entra sent for each sign-in attempt, so an administrator can see WHY a person was
 * refused (typically: no group claim, group names instead of object IDs, or IDs that match no mapping line).
 * Stores claim values only: never the raw assertion, signature or certificate. Keeps the last KEEP per connection.
 */
class SamlDiagnostics
{
    public const KEEP = 20;
    private const MAX_VALUES = 100;
    private const MAX_LEN = 200;

    /**
     * Summarise the group-bearing claims of a verified assertion.
     *
     * @param  array<string, list<string>>  $attrs
     * @return array{present: bool, source: ?string, raw: list<string>, overage: bool, looks_like_names: bool}
     */
    public static function claimsFrom(array $attrs, array $claimNames): array
    {
        $raw = [];
        $source = null;
        // Entra emits the same group values either as the groups claim or, with "Emit groups as role claims", as the role claim.
        foreach (['groups' => (array) ($claimNames['groups'] ?? []), 'role' => (array) ($claimNames['roles'] ?? [])] as $kind => $names) {
            foreach ($names as $name) {
                if (isset($attrs[$name])) {
                    $source ??= $kind;
                    foreach ((array) $attrs[$name] as $v) {
                        $v = trim((string) $v);
                        if ($v !== '') {
                            $raw[] = $v;
                        }
                    }
                }
            }
        }
        $raw = array_values(array_unique($raw));

        $overage = false;
        foreach ((array) ($claimNames['groups_overage'] ?? []) as $name) {
            $overage = $overage || isset($attrs[$name]);
        }

        return [
            'present' => $raw !== [],
            'source' => $source,
            'raw' => $raw,
            'overage' => $overage,
            'looks_like_names' => $raw !== [] && collect($raw)->contains(fn ($v) => Guid::normalise($v) === null),
        ];
    }

    /** Normalised group IDs a claim summary carries (GUIDs lower-cased and stripped; anything else lower-cased as is). */
    public static function normalisedGroups(array $claims): array
    {
        return array_values(array_unique(array_map(
            fn ($v) => Guid::normalise($v) ?? strtolower(trim($v)),
            (array) ($claims['raw'] ?? [])
        )));
    }

    /**
     * @param  ?array  $claims  result of claimsFrom(); null when the assertion was refused before any claim was trusted
     * @param  list<string>  $roles  roles resolved from the groups
     */
    public function record(SamlConnection $c, string $outcome, string $reason, ?SamlIdentity $identity, ?array $claims, ?string $email, array $roles = []): void
    {
        $claims ??= $identity?->claims;
        $raw = array_slice(array_map(fn ($v) => mb_substr((string) $v, 0, self::MAX_LEN), (array) ($claims['raw'] ?? [])), 0, self::MAX_VALUES);

        SamlLoginDiagnostic::query()->create([
            'saml_connection_id' => $c->id,
            'occurred_at' => now(),
            'outcome' => $outcome,
            'reason' => mb_substr($reason, 0, 64),
            'email' => $email ? mb_substr($email, 0, 255) : null,
            'name_id' => ($identity?->nameId ?? $claims['name_id'] ?? null) ? mb_substr((string) ($identity?->nameId ?? $claims['name_id']), 0, 255) : null,
            'authn_instant' => isset($claims['authn_instant']) && is_int($claims['authn_instant']) && $claims['authn_instant'] > 0 ? \Illuminate\Support\Carbon::createFromTimestamp($claims['authn_instant']) : null,
            'tenant_id' => ($identity?->tenantId ?? $claims['tenant'] ?? null) ? mb_substr((string) ($identity?->tenantId ?? $claims['tenant']), 0, 64) : null,
            'groups_claim_present' => (bool) ($claims['present'] ?? false),
            'groups_claim_source' => $claims['source'] ?? null,
            'groups' => $raw,
            'groups_look_like_names' => (bool) ($claims['looks_like_names'] ?? false),
            'groups_overage' => (bool) ($claims['overage'] ?? false),
            'roles' => array_values($roles),
        ]);

        $keep = SamlLoginDiagnostic::query()->where('saml_connection_id', $c->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::KEEP)->pluck('id');
        if ($keep->count() >= self::KEEP) {
            SamlLoginDiagnostic::query()->where('saml_connection_id', $c->id)->whereNotIn('id', $keep)->delete();
        }
    }

    /**
     * Plain-English reading of one entry, using the connection's CURRENT mapping so fixing the mapping shows up
     * straight away.
     *
     * @return array{hint: ?string, matched: list<string>, received: list<array{value:string, matched:bool, guid:bool}>}
     */
    public static function explain(SamlLoginDiagnostic $d, SamlConnection $c): array
    {
        $mapped = collect((array) $c->group_role_map)->pluck('group_id')
            ->map(fn ($g) => Guid::normalise((string) $g) ?? strtolower(trim((string) $g)))->all();

        $received = collect((array) $d->groups)->map(function ($v) use ($mapped) {
            $n = Guid::normalise((string) $v);

            return ['value' => (string) $v, 'guid' => $n !== null, 'matched' => $n !== null && in_array($n, $mapped, true)];
        })->all();
        $matched = collect($received)->where('matched', true)->pluck('value')->values()->all();

        $hint = null;
        if ($d->reason === 'reauth_stale') {
            $hint = 'Microsoft reused an old sign-in. DomainDash asked Microsoft to prompt again; if this repeats check Conditional Access sign-in frequency.';
        } elseif ($d->groups_overage) {
            $hint = 'Entra sent too many groups to fit in the sign-in token (groups overage). In the Entra enterprise application, assign the groups to the application and set the group claim to "Groups assigned to the application".';
        } elseif (! $d->isSuccess() && in_array($d->reason, ['no_group_match', 'no_groups_claim'], true)) {
            if (! $d->groups_claim_present) {
                $hint = 'No groups claim was received. Add a group claim in Entra: Attributes & Claims > Add a group claim > Security groups > Source attribute: Group ID.';
            } elseif ($d->groups_look_like_names) {
                $hint = 'Entra is sending group names; change the source attribute to Group ID (the group claim must carry object IDs, not names).';
            } elseif ($matched === []) {
                $hint = 'Groups were received but none match a mapping line. Copy the right Object ID from the list above into Group to role mapping.';
            }
        }

        return ['hint' => $hint, 'matched' => $matched, 'received' => $received];
    }
}
