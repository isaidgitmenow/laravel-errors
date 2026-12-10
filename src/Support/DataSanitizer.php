<?php
// file: src/Support/DataSanitizer.php  (2.0)

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

final class DataSanitizer
{
    private const MAX_DEPTH  = 8;
    private const MAX_NODES  = 2000;
    private const MAX_STRING = 8192;

    /**
     * @param  array<array-key, mixed> $data
     * @param  array<array-key, string> $sensitiveKeys
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $data, array $sensitiveKeys = []): array
    {
        $budget = self::MAX_NODES;

        return self::walk($data, $sensitiveKeys, 0, $budget);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, string> $keys
     * @return array<array-key, mixed>
     */
    private static function walk(array $data, array $keys, int $depth, int &$budget): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['__truncated' => '[max-depth-' . self::MAX_DEPTH . ']'];   // F-08: array auto-referențiat → fatal neprins
        }

        $out = [];
        foreach ($data as $k => $v) {
            if ($budget-- <= 0) {   // MAX_NODES noduri păstrate, al (MAX_NODES + 1)-lea e marcat
                $out['__truncated'] = '[max-nodes-' . self::MAX_NODES . ']';
                break;
            }

            $out[$k] = match (true) {
                self::isSensitive((string) $k, $keys)  => Masker::REDACTED,
                is_array($v)                          => self::walk($v, $keys, $depth + 1, $budget),
                $v instanceof \Closure                => '[Closure]',
                is_resource($v) || str_starts_with(gettype($v), 'resource') => '[resource]',
                is_object($v)                         => self::stringify($v),
                is_string($v)                         => self::string($v),
                is_float($v) && ! is_finite($v)       => self::nonFinite($v),   // json_encode() refuză INF/NAN
                default                               => $v,
            };
        }

        return $out;
    }

    private static function stringify(object $v): string
    {
        if (! $v instanceof \Stringable) {
            return '[' . $v::class . ']';
        }
        try {
            $s = (string) $v;   // __toString() poate arunca (model neîncărcat)
        } catch (\Throwable) {
            return '[' . $v::class . ']';
        }

        return self::string($s);
    }

    /** Fără cast (string): PHP 8.5 emite warning la conversia lui NAN. */
    private static function nonFinite(float $v): string
    {
        return is_nan($v) ? 'NAN' : ($v > 0 ? 'INF' : '-INF');
    }

    /**
     * UTF-8 valid garantat: secvențele invalide devin U+FFFD, iar trunchierea (pe bytes, ca buget) nu taie
     * un caracter în două (mb_strcut). Altfel json_encode() eșuează în sink-ul de audit și în răspunsul API.
     */
    private static function string(string $s): string
    {
        if (! mb_check_encoding($s, 'UTF-8')) {
            $s = mb_scrub($s, 'UTF-8');
        }

        return strlen($s) > self::MAX_STRING ? mb_strcut($s, 0, self::MAX_STRING, 'UTF-8') . '…[truncated]' : $s;
    }

    /** @param array<array-key, string> $sensitiveKeys */
    private static function isSensitive(string $key, array $sensitiveKeys): bool
    {
        $key = strtolower($key);
        foreach ($sensitiveKeys as $s) {
            $s = strtolower(trim((string) $s));
            // Un '' în errors.sanitize (ex. dintr-un env gol) s-ar potrivi cu ORICE cheie și ar goli tot contextul.
            if ($s !== '' && str_contains($key, $s)) {
                return true;
            }
        }

        return false;
    }
}
