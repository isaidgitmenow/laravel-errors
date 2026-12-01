<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\Audit;

#[Audit(category: 'fraud')]
class AuditedQuietChildException extends QuietParentException {}
