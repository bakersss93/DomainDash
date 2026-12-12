<?php

namespace App\Support;

use App\Models\Domain;
use App\Models\HostingService;
use App\Models\InternetService;
use App\Models\SslCertificate;
use App\Models\User;
use App\Services\Microsoft\Licensing\M365Overview;

/**
 * Does a customer's account actually have a given service? Drives the customer sidebar, the dashboard tiles and the
 * quiet redirect from an empty customer page, so a customer is only ever offered what there is something to show for.
 * Only the user's own assigned clients count. Staff are not subject to the rule (has() is true for them).
 * The answer is cached for the current request only.
 */
final class CustomerServices
{
    public const KEYS = ['domains', 'ssl', 'hosting', 'internet', 'm365', 'barracuda'];

    public static function has(?User $user, string $service): bool
    {
        if (! $user) {
            return false;
        }
        if ($user->isStaff()) {
            return true;
        }

        return self::owns($user, $service);
    }

    /** True when the user's own clients have the service, regardless of role (used for tiles and customer pages). */
    public static function owns(User $user, string $service): bool
    {
        if (! in_array($service, self::KEYS, true)) {
            throw new \InvalidArgumentException("Unknown service [{$service}].");
        }
        $bag = request()->attributes;
        $key = 'customer_services.'.$user->getKey().'.'.$service;
        if ($bag->has($key)) {
            return (bool) $bag->get($key);
        }

        $clientIds = $user->clients()->pluck('clients.id');
        $has = match ($service) {
            'domains' => Domain::query()->whereIn('client_id', $clientIds)->exists(),
            'ssl' => SslCertificate::query()->whereIn('client_id', $clientIds)->exists(),
            'hosting' => HostingService::query()->whereIn('client_id', $clientIds)->exists(),
            'internet' => InternetService::query()->whereIn('client_id', $clientIds)->exists(),
            'm365' => M365Overview::customerClientIds($user)->isNotEmpty(),
            'barracuda' => \App\Services\Barracuda\BarracudaOverview::customerClientIds($user)->isNotEmpty(),
        };
        $bag->set($key, $has);

        return $has;
    }
}
