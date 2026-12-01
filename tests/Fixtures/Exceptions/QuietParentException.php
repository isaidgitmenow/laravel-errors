<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\DontReport;

/** #[DontReport] parent whose #[Audit] subclass must still be audited. */
#[DontReport]
class QuietParentException extends \RuntimeException {}
