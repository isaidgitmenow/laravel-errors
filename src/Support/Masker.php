<?php
// file: src/Support/Masker.php  (2.1)

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

final class Masker
{
    public const REDACTED = '[REDACTED]';

    public static function mask(mixed $value, string $mask): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (! is_scalar($value) && ! $value instanceof \Stringable) {
            return self::REDACTED;   // array/obiect marcat sensibil: nu încercăm să fim deștepți
        }

        try {
            $s = (string) $value;   // __toString() poate arunca (model neîncărcat): o valoare, nu tot contextul
        } catch (\Throwable) {
            return self::REDACTED;
        }

        // Pe caractere, nu pe bytes: tăierea unui caracter multibyte (ș, é, emoji) produce UTF-8 invalid,
        // iar json_encode() din sink-ul de audit / răspunsul API eșuează.
        $len = mb_strlen($s, 'UTF-8');

        return match ($mask) {
            'last4'      => $len > 4 ? str_repeat('*', 4) . mb_substr($s, -4, null, 'UTF-8') : str_repeat('*', $len),
            'first_last' => $len > 2
                ? mb_substr($s, 0, 1, 'UTF-8') . str_repeat('*', 3) . mb_substr($s, -1, null, 'UTF-8')
                : str_repeat('*', $len),
            'email'      => self::email($s),
            // HMAC, nu sha256 simplu: IBAN/CNP/PAN au spații mici cu checksum → brute-force-abile cu un dicționar.
            'hash'       => 'hmac:' . substr(hash_hmac('sha256', $s, (string) config('app.key')), 0, 12),
            'length'     => '[REDACTED:' . $len . ']',
            default      => self::REDACTED,
        };
    }

    private static function email(string $s): string
    {
        $at = strrpos($s, '@');
        if ($at === false || $at === 0) {
            return self::REDACTED;
        }

        return mb_substr($s, 0, 1, 'UTF-8') . '***' . substr($s, $at);   // $at = offset de byte al lui '@' (ASCII): sigur
    }
}
