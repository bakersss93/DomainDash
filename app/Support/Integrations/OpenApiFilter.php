<?php

namespace App\Support\Integrations;

/** Removes the paths (and tags) of switched-off integrations from the OpenAPI document served to Administrators. */
final class OpenApiFilter
{
    /** integration => [path prefixes, tag names] */
    private const MAP = [
        Integrations::SYNERGY => [['/v1/domains', '/v1/services/hosting', '/v1/services/ssl', '/v1/domain-pricing'], ['Domains', 'DNS', 'Hosting', 'SSL', 'Domain Pricing']],
        Integrations::VOCUS => [['/v1/services/internet'], ['Internet']],
        Integrations::HALO => [['/v1/tickets'], ['Tickets']],
    ];

    /** @return string[] keys of the API-relevant integrations that are off */
    public static function disabled(): array
    {
        return array_values(array_filter(array_keys(self::MAP), fn ($k) => Integrations::disabled($k)));
    }

    public static function apply(array $spec): array
    {
        foreach (self::disabled() as $key) {
            [$prefixes, $tags] = self::MAP[$key];
            foreach (array_keys($spec['paths'] ?? []) as $path) {
                foreach ($prefixes as $p) {
                    if ($path === $p || str_starts_with($path, $p . '/')) {
                        unset($spec['paths'][$path]);
                    }
                }
            }
            if (isset($spec['tags'])) {
                $spec['tags'] = array_values(array_filter($spec['tags'], fn ($t) => ! in_array($t['name'] ?? '', $tags, true)));
            }
        }

        return $spec;
    }
}
