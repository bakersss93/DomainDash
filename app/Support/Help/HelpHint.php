<?php

namespace App\Support\Help;

/**
 * Turns "see the setup guide" into a safe link. Messages stay plain text: the link is rendered separately from an
 * article key ("category/slug"), only for users who may read that article, and always opens in a new tab.
 */
final class HelpHint
{
    public const PARTNER = 'integrations/microsoft-partner-connection';
    public const LICENSING = 'integrations/microsoft-365-licensing';
    public const HALO = 'integrations/halopsa-connection';
    public const BARRACUDA = 'integrations/barracuda-connection';
    public const CLIENT_SIGN_IN = 'security/client-microsoft-sign-in';
    public const STAFF_SAML = 'security/staff-sso-saml';
    public const QUEUE = 'platform/sync-scheduler';
    public const PLATFORM_HTTPS = 'platform/platform-https';

    /** Provider (sync_runs.provider) => article. */
    private const BY_PROVIDER = [
        'microsoft_partner' => self::PARTNER,
        'microsoft_365' => self::LICENSING,
        'barracuda' => self::BARRACUDA,
    ];

    /** Removes legacy "(see docs/....md)" and "See README → …" fragments that older runs stored inside their messages. */
    public static function strip(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }
        $clean = preg_replace('#\s*\((?:see\s+)?(?:the\s+)?`?(?<![A-Za-z0-9-])docs/[^)]*\)#i', '', $message);
        $clean = preg_replace('#\s*(?:see\s+)?`?(?<![A-Za-z0-9-])docs/[A-Za-z0-9_./-]+\.md`?#i', '', (string) $clean);

        // "See README → Queue worker." / "(… See README → Queue worker)" from older builds.
        $clean = preg_replace('#\s*See (?:the )?README[^.)]*(?:\.|(?=\)))#iu', '', (string) $clean);
        $clean = preg_replace('#\(\s*([^()]*?)\s*\)#u', '($1)', (string) $clean);

        return trim((string) $clean);
    }

    /** Article for a sync run: queue-worker problems go to the scheduler/queue guide, otherwise by provider. */
    public static function articleForRun(?string $provider, ?string $error): ?string
    {
        if ($error !== null && preg_match('/queue worker|did not pick up the job/i', $error)) {
            return self::QUEUE;
        }

        return self::articleForProvider($provider);
    }

    public static function articleForProvider(?string $provider): ?string
    {
        return self::BY_PROVIDER[(string) $provider] ?? null;
    }

    /** URL of the article, or null when unknown or when the signed-in user may not read it. */
    public static function url(?string $article): ?string
    {
        if (! $article || ! str_contains($article, '/')) {
            return null;
        }
        [$category, $slug] = explode('/', $article, 2);

        return HelpRepository::make()->find(auth()->user(), $category, $slug) !== null
            ? route('help.show', [$category, $slug])
            : null;
    }
}
