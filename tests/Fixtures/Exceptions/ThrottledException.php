<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;

#[RateLimit(max: 1, intervalInMinutes: 1, by: 'class')]
class ThrottledException extends \RuntimeException {}
