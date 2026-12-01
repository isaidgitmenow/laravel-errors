<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\Audit;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;

#[DontReport]
#[Audit(category: 'billing')]
class AuditedQuietException extends \RuntimeException {}
