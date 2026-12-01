<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\LogAs;

/** Unmapped (no #[HttpCode]): the level is registered on the class itself. */
#[LogAs('critical')]
class CriticalLevelException extends \RuntimeException {}
