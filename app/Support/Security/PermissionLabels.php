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
            'barracuda.view' => ['label' => 'Barracuda: open the section', 'description' => 'Shows the Barracuda email security page for the client(s) the user is assigned to. Each card below needs its own permission. Customers also need an assigned client with a Barracuda account.'],
            'barracuda.products.view' => ['label' => 'Barracuda: products and health', 'description' => 'Shows which Barracuda products the client has and whether each is healthy.'],
            'barracuda.alerts.view' => ['label' => 'Barracuda: open alerts', 'description' => 'Shows the client\'s open Barracuda alerts with severity and, where Barracuda supplies one, a link to the alert in Barracuda.'],
            'barracuda.reports.view' => ['label' => 'Barracuda: reports', 'description' => 'Shows the Value report and AI risk report figures Barracuda provides for the client.'],
            'barracuda.stats.view' => ['label' => 'Barracuda: email statistics', 'description' => 'Shows email statistics (allowed, blocked, quarantined) for the client\'s domains when Barracuda provides them.'],
            'barracuda.portal.link' => ['label' => 'Barracuda: link to the quarantine portal', 'description' => 'Shows a link to Barracuda\'s own portal where users manage their quarantined email.'],
            'barracuda.request.release' => ['label' => 'Barracuda request: release a quarantined message', 'description' => 'Lets the user ask support (a HaloPSA ticket) to release a quarantined message. Off for customers by default.'],
            'barracuda.request.report-suspicious' => ['label' => 'Barracuda request: report a suspicious email', 'description' => 'Lets the user report a suspicious email to support (a HaloPSA ticket), optionally with pasted message headers. Off for customers by default.'],
            'barracuda.request.allowblock' => ['label' => 'Barracuda request: allow or block a sender', 'description' => 'Lets the user ask support (a HaloPSA ticket) to add an address or domain to the allow or block list. Off for customers by default.'],
            'barracuda.request.policy' => ['label' => 'Barracuda request: change filter policy', 'description' => 'Lets the user ask support (a HaloPSA ticket) for a change to the email filtering policy. Off for customers by default.'],
            'barracuda.manage' => ['label' => 'Barracuda: manage connection and mapping', 'description' => 'Staff only: Barracuda connection settings, account mapping and request settings. It cannot be granted to customer roles.'],
            'barracuda.billing' => ['label' => 'Barracuda: HaloPSA billing comparison', 'description' => 'Staff only: links Barracuda products to HaloPSA recurring invoice lines and compares them. It cannot be granted to customer roles.'],
            'help.integrations.view' => [
                'label' => 'Help: integration set-up guides',
                'description' => 'Lets staff open the integration configuration articles in Support > Help (API keys, certificates, single sign-on, backups). Staff only: it cannot be granted to customer roles.',
            ],
        ];
    }
}
