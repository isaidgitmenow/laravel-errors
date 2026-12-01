<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\RetryAfter;

#[HttpCode(402)]
#[RetryAfter(30)]
class MappedPaymentException extends \RuntimeException {}
