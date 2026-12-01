<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

/** Laravel never reports a ShouldntReport exception, mapped or not. */
#[HttpCode(422)]
class MappedShouldntReportException extends \DomainException implements ShouldntReport {}
