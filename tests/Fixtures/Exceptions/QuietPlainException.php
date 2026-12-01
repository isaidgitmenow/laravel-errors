<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\DontReport;

/** #[DontReport] without any attribute that triggers map(). */
#[DontReport]
class QuietPlainException extends \RuntimeException {}
