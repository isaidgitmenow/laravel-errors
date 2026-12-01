<?php
// file: src/Support/CriticalLog.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Un pachet de error handling care tace când eșuează nu e „self-healing", e invizibil. */
final class CriticalLog
{
    private const WINDOW = 60;

    /** @var array<string, int>  dedupe în proces când store-ul de cache e indisponibil */
    private static array $seen = [];

    /** @param array<string, mixed> $context */
    public static function once(string $message, Throwable $failure, array $context = []): void
    {
        $key = 'laravel-errors:critical:' . md5($message . '|' . $failure::class . '|' . $failure->getMessage());

        if (! self::firstInWindow($key)) {
            return;
        }

        try {
            Log::critical("[laravel-errors] {$message}: {$failure->getMessage()}", $context + [
                'exception' => $failure,
            ]);
        } catch (Throwable) {
            // ultimul strat: dacă nici logger-ul nu merge, nu mai avem ce face în siguranță
        }
    }

    /** Dedupe separat de logare: un store căzut (Redis jos) e exact momentul în care trebuie să logăm. */
    private static function firstInWindow(string $key): bool
    {
        try {
            return Cache::add($key, 1, self::WINDOW);
        } catch (Throwable) {
            $now = time();
            if (isset(self::$seen[$key]) && self::$seen[$key] > $now - self::WINDOW) {
                return false;
            }
            if (count(self::$seen) >= 1000) {
                self::$seen = [];   // limită de memorie pentru workerii long-running
            }
            self::$seen[$key] = $now;

            return true;
        }
    }
}
