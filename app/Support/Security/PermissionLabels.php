<?php

namespace App\Support\Security;

/**
 * Friendly names for permissions that need an explanation on Admin > Roles & Permissions.
 * Permissions not listed here are shown by their key only.
 */
class PermissionLabels
{
    /** @return array<string,array{label:string,description:string}> */
    public static function all(): array
    {
        return [
            'm365.view' => [
                'label' => 'Microsoft 365 licences: view',
                'description' => 'Shows the Microsoft 365 licence packages and which users hold which licence, for the client(s) the user is assigned to. Read-only. Customers need an assigned client that has a Microsoft tenant.',
            ],
            'm365.billing' => [
                'label' => 'Microsoft 365: HaloPSA billing comparison',
                'description' => 'Links licence packages to HaloPSA recurring invoice lines, compares billed and licensed quantities and can push quantities to HaloPSA. Staff only: it cannot be granted to customer roles.',
            ],
            'help.integrations.view' => [
                'label' => 'Help: integration set-up guides',
                'description' => 'Lets staff open the integration configuration articles in Support > Help (API keys, certificates, single sign-on, backups). Staff only: it cannot be granted to customer roles.',
            ],
        ];
    }
}
