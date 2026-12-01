<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Audit;

use Illuminate\Support\Facades\DB;
use Isaidgitmenow\LaravelErrors\Contracts\AuditSink;

final class DatabaseAuditSink implements AuditSink
{
    /** Tabela vine din errors.audit.table — aceeași valoare pe care o folosește migrarea publicată. */
    public function __construct(private readonly string $table = 'error_audit_log') {}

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

        DB::table($this->table)->insert($data);
    }
}
