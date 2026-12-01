<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

/** No attributes of its own: inherits #[HttpCode(402)] and #[RetryAfter(30)]. */
class MappedCardDeclinedException extends MappedPaymentException {}
