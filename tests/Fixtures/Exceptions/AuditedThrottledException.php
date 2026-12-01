<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\Audit;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;

#[Audit(category: 'security')]
#[RateLimit(max: 1, intervalInMinutes: 1, by: 'class')]
class AuditedThrottledException extends \RuntimeException {}
