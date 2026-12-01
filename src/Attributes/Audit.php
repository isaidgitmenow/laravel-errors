<?php
// file: src/Attributes/Audit.php  (3.0)

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Audit
{
    public function __construct(
        public string $retention = '7 years',   // orice string acceptat de DateInterval / Carbon::add()
        public string $category = 'general',
    ) {
        if (! preg_match('/^[a-z][a-z0-9_\-]{1,63}$/', $category)) {
            throw new \InvalidArgumentException("Audit category [{$category}] must be lowercase kebab/snake, 2–64 chars.");
        }

        // Validat aici, nu la runtime: o greșeală ('7 yeras') ar face AuditReporter să arunce la fiecare apariție,
        // fără niciun rând de audit. Așa, errors:cache / errors:doctor / scanarea eșuează vizibil.
        try {
            $interval = \Carbon\CarbonInterval::make($retention);
        } catch (\Throwable) {
            $interval = null;
        }
        if ($interval === null || strlen($retention) > 32) {
            throw new \InvalidArgumentException("Audit retention [{$retention}] must be an interval such as '7 years' or '90 days' (max 32 chars).");
        }
    }
}
