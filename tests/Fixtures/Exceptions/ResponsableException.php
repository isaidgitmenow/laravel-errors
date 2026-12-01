<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Response;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

#[HttpCode(400)]
class ResponsableException extends \RuntimeException implements Responsable
{
    public function toResponse($request): Response
    {
        return new Response('custom responsable', 400);
    }
}
