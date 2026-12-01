<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions;

use Illuminate\Contracts\Config\Repository;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

/** Declares Laravel's per-exception hooks; the mapped wrapper must delegate to them. */
#[HttpCode(418)]
class DelegatingException extends \RuntimeException
{
    public static ?string $reportedWith = null;

    /** Resolved through the container, like Laravel does for report() methods. */
    public function report(Repository $config): bool
    {
        self::$reportedWith = $config::class;

        return true;
    }

    public function render(mixed $request): \Illuminate\Http\Response
    {
        return new \Illuminate\Http\Response('rendered by the original', 418);
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return ['from' => 'original'];
    }
}
