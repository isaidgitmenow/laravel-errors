<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

#[HttpCode(400)]
class ProtectedReportException extends \RuntimeException
{
    protected function report(): void {}
}
