<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Response;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

/** Has a mapped attribute, but wrap() leaves a Responsable unwrapped: #[DontReport] must still apply. */
#[HttpCode(409)]
#[DontReport]
class QuietResponsableException extends \RuntimeException implements Responsable
{
    public function toResponse($request): Response
    {
        return new Response('quiet responsable', 409);
    }
}
