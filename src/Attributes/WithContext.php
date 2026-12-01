<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Attributes;

use Attribute;

/**
 * Extract public properties and/or method return values as contextual data.
 *
 * Usage on a class (extract the listed public properties — only those, never all of them):
 * #[WithContext(['user_id', 'transaction_id'])]
 *
 * Usage on a method (call method at report time, must return array):
 * #[WithContext]
 * public function gatherStripeIntel(): array { ... }
 *
 * The `sensitive` parameter masks values by key:
 * - on the class, it applies to the listed properties and to the arrays returned by every method;
 * - on a method, it applies only to the array returned by that method.
 * #[WithContext(sensitive: ['iban' => 'last4'])]
 * #[Sensitive] on a property takes precedence over a class-level mask for that property.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class WithContext
{
    /**
     * @param list<string>          $properties
     * @param array<string, string> $sensitive   cheie → mască (vezi mai sus unde se aplică)
     */
    public function __construct(public array $properties = [], public array $sensitive = []) {}
}
