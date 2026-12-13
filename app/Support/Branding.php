<?php

namespace App\Support;

use App\Models\Setting;

/** Single source of truth for the platform company name (Settings > Branding > Company name). */
class Branding
{
    public static function companyName(): string
    {
        $name = null;
        try {
            $name = data_get((array) Setting::get('branding', []), 'company_name');
        } catch (\Throwable) {
            // settings table unavailable (very early boot): fall through to the app name
        }

        $name = trim((string) $name);
        if ($name !== '') {
            return $name;
        }

        $app = trim((string) config('app.name'));

        return ($app !== '' && $app !== 'Laravel') ? $app : 'DomainDash';
    }

    /**
     * Login page background (Settings > Branding > Login page background). Null while unset, so the guest pages
     * keep their theme-aware look. When set the login pages ignore the dark-mode preference entirely.
     *
     * @return array{bg:string,bg2:?string,css:string,tone:string,text:string}|null
     *         tone is 'dark' (light text) or 'light' (dark text); text is the hex colour used on the background.
     */
    public static function loginBackground(): ?array
    {
        try {
            $b = (array) Setting::get('branding', []);
        } catch (\Throwable) {
            return null;
        }

        $bg = self::hex($b['login_bg'] ?? null);
        if ($bg === null) {
            return null;
        }
        $bg2 = self::hex($b['login_bg2'] ?? null);

        $dark = '#111827';
        $light = '#ffffff';
        $against = array_filter([$bg, $bg2]);
        $worst = fn (string $text) => min(array_map(fn ($c) => self::contrast($text, $c), $against));
        $tone = $worst($light) >= $worst($dark) ? 'dark' : 'light';

        return [
            'bg' => $bg,
            'bg2' => $bg2,
            'css' => $bg2 ? "background-color:{$bg};background-image:linear-gradient(160deg,{$bg},{$bg2});" : "background-color:{$bg};",
            'tone' => $tone,
            'text' => $tone === 'dark' ? $light : $dark,
        ];
    }

    /** A normalised #rrggbb (lower case) or null when the value is not a valid six digit hex colour. */
    public static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : null;
    }

    /** WCAG 2.x relative luminance of #rrggbb. */
    public static function luminance(string $hex): float
    {
        $c = array_map(function ($v) {
            $v = hexdec($v) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    /** WCAG contrast ratio between two #rrggbb colours (1 to 21). */
    public static function contrast(string $a, string $b): float
    {
        [$hi, $lo] = [max(self::luminance($a), self::luminance($b)), min(self::luminance($a), self::luminance($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }
}
