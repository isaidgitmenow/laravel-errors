<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** An HttpException subclass: in Laravel's $internalDontReport. */
#[ErrorCode('ORDER_MISSING')]
class MappedNotFoundException extends NotFoundHttpException {}
