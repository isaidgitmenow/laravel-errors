<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Illuminate\Validation\ValidationException;
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;

/** A framework exception (pass-through) with only an #[ErrorCode]: Laravel must keep handling it. */
#[ErrorCode('ORDER_INVALID')]
class CodedValidationException extends ValidationException {}
