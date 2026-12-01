<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

/** Mapped, but not a RuntimeException: rules for RuntimeException must not hit its wrapper. */
#[HttpCode(409)]
class MappedConflictException extends \DomainException {}
