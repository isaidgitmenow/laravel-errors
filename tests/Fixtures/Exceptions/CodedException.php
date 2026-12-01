<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[HttpCode(422)]
#[ErrorCode('INSUFFICIENT_FUNDS')]
#[WithContext(['accountId', 'password'])]
class CodedException extends \RuntimeException
{
    public function __construct(public int $accountId = 7, public string $password = 'hunter2')
    {
        parent::__construct('Not enough money.');
    }
}
