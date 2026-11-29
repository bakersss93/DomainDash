<?php

namespace App\Services\Microsoft\Licensing;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * skuPartNumber (String_Id) -> product name, from Microsoft's "Product names and service plan identifiers for
 * licensing" list. A snapshot ships in resources/data/m365-products.json; `php artisan m365:refresh-product-names`
 * downloads the current CSV from Microsoft into storage/app/m365-products.json, which takes precedence.
 */
class M365ProductNames
{
    public const SOURCE_URL = 'https://download.microsoft.com/download/e/3/e/e3e9faf2-f28b-490a-9ada-c6089a1fc5b0/Product%20names%20and%20service%20plan%20identifiers%20for%20licensing.csv';
    public const ALLOWED_HOSTS = ['download.microsoft.com', 'learn.microsoft.com'];
    private const MAX_BYTES = 20_000_000;
    private const MAX_REDIRECTS = 3;

    private static ?array $memo = null;

    public static function bundledPath(): string
    {
        return resource_path('data/m365-products.json');
    }

    public static function refreshedPath(): string
    {
        return storage_path('app/m365-products.json');
    }

    public static function forget(): void
    {
        self::$memo = null;
    }

    /** @return array<string,string> lower-cased skuPartNumber => product name */
    public static function map(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $map = [];
        foreach ([self::bundledPath(), self::refreshedPath()] as $file) {
            if (! is_file($file)) {
                continue;
            }
            $data = json_decode((string) @file_get_contents($file), true);
            foreach (is_array($data) ? $data : [] as $part => $name) {
                if (is_string($part) && is_string($name) && $name !== '') {
                    $map[strtolower($part)] = $name;
                }
            }
        }

        return self::$memo = $map;
    }

    public static function name(string $skuPartNumber): ?string
    {
        return self::map()[strtolower(trim($skuPartNumber))] ?? null;
    }

    /** Friendly name, falling back to the skuPartNumber itself. */
    public static function nameOr(string $skuPartNumber): string
    {
        return self::name($skuPartNumber) ?? $skuPartNumber;
    }

    /**
     * Download and parse the CSV (fixed Microsoft hosts only, https, redirects followed manually and only to the same
     * allow-list). Returns the number of products and writes storage/app/m365-products.json.
     *
     * @throws \RuntimeException
     */
    public function refresh(?string $url = null): int
    {
        $csv = $this->download($url ?? self::SOURCE_URL);
        $map = self::parseCsv($csv);
        if (count($map) < 100) {
            throw new \RuntimeException('The downloaded file did not look like the Microsoft product list (only '.count($map).' products); nothing was changed.');
        }

        ksort($map, SORT_NATURAL | SORT_FLAG_CASE);
        $target = self::refreshedPath();
        $tmp = $target.'.tmp';
        if (@file_put_contents($tmp, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX) === false || ! @rename($tmp, $target)) {
            throw new \RuntimeException('Could not write '.$target.'.');
        }
        self::forget();

        return count($map);
    }

    /** @return array<string,string> */
    public static function parseCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);

        $header = fgetcsv($handle, 0, ',', '"', '');
        $map = [];
        if (is_array($header)) {
            $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
            $iName = array_search('product_display_name', $header, true);
            $iId = array_search('string_id', $header, true);
            if ($iName !== false && $iId !== false) {
                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    $id = trim((string) ($row[$iId] ?? ''));
                    $name = trim((string) ($row[$iName] ?? ''));
                    if ($id !== '' && $name !== '' && preg_match('/^[A-Za-z0-9_\-.]{1,120}$/', $id) && ! isset($map[$id])) {
                        $map[$id] = mb_substr($name, 0, 255);
                    }
                }
            }
        }
        fclose($handle);

        return $map;
    }

    private function download(string $url): string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! self::allowedUrl($url)) {
                throw new \RuntimeException('Refusing to download from a host that is not a Microsoft download host.');
            }

            try {
                $response = Http::withoutRedirecting()->timeout(60)->withHeaders(['Accept' => 'text/csv,*/*'])->get($url);
            } catch (Throwable $e) {
                throw new \RuntimeException('The download failed ('.class_basename($e).').');
            }

            if ($response->redirect()) {
                $url = (string) $response->header('Location');
                continue;
            }
            if (! $response->successful()) {
                throw new \RuntimeException('Microsoft answered HTTP '.$response->status().'.');
            }
            $body = $response->body();
            if (strlen($body) > self::MAX_BYTES) {
                throw new \RuntimeException('The downloaded file is unexpectedly large.');
            }

            return $body;
        }

        throw new \RuntimeException('Too many redirects.');
    }

    public static function allowedUrl(string $url): bool
    {
        $p = parse_url($url);

        return is_array($p)
            && strtolower((string) ($p['scheme'] ?? '')) === 'https'
            && in_array(strtolower((string) ($p['host'] ?? '')), self::ALLOWED_HOSTS, true)
            && ! isset($p['user'], $p['pass'])
            && (! isset($p['port']) || (int) $p['port'] === 443);
    }
}
