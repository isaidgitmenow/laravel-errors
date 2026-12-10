<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Audit;

use Illuminate\Support\Facades\DB;
use Isaidgitmenow\LaravelErrors\Contracts\AuditSink;

final class DatabaseAuditSink implements AuditSink
{
    /**
     * Tabela vine din errors.audit.table — aceeași valoare pe care o folosește migrarea publicată.
     * Conexiunea vine din errors.audit.connection (null = conexiunea default). O conexiune dedicată (chiar spre
     * aceeași bază de date) are propria sesiune: rândul de audit nu se pierde când tranzacția aplicației, în care
     * s-a apelat report($e), e anulată, și nu eșuează într-o tranzacție deja compromisă (PostgreSQL).
     */
    public function __construct(
        private readonly string $table = 'error_audit_log',
        private readonly ?string $connection = null,
    ) {}

    public function write(AuditRecord $record): void
    {
        $data = $record->toArray();
        // INVALID_UTF8_SUBSTITUTE + PARTIAL_OUTPUT_ON_ERROR: o valoare ne-encodabilă (byte invalid, INF/NAN care
        // n-a trecut prin DataSanitizer) nu are voie să piardă rândul de audit; e înlocuită, nu aruncată.
        // Ce rămâne ne-recuperabil (adâncime) aruncă: niciodată `false` inserat tăcut într-o coloană json.
        $context = json_encode(
            $data['context'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
        if ($context === false) {
            throw new \JsonException('Audit context could not be encoded: ' . json_last_error_msg());
        }
        $data['context'] = $context;

        // Coloanele text vin din date pe care nu le controlăm (mesajul excepției, header-ul X-Request-Id): UTF-8 valid
        // și tăiate la dimensiunea coloanei din migrare, altfel MySQL strict respinge rândul („Data too long").
        foreach (self::COLUMN_BYTES as $column => $bytes) {
            if (isset($data[$column]) && is_string($data[$column])) {
                $data[$column] = self::fit($data[$column], $bytes);
            }
        }

        DB::connection($this->connection)->table($this->table)->insert($data);
    }

    /** Dimensiunile din migrările publicate (string = 255, text = 65 535 bytes, retention = 32). */
    private const COLUMN_BYTES = [
        'error_id'        => 255,
        'exception_class' => 255,
        'message'         => 65535,
        'error_code'      => 255,
        'log_level'       => 255,
        'category'        => 255,
        'retention'       => 32,
        'user_id'         => 255,
        'request_id'      => 255,
    ];

    private static function fit(string $value, int $bytes): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_scrub($value, 'UTF-8');
        }

        return strlen($value) > $bytes ? mb_strcut($value, 0, $bytes, 'UTF-8') : $value;
    }
}
