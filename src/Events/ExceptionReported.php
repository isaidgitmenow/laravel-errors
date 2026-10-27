<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Events;

use Throwable;

final readonly class ExceptionReported
{
    /**
     * @param array<string, mixed> $sanitizedContext
     * @param list<class-string>   $reportersRun
     */
    public function __construct(
        public Throwable $exception,
        public string $errorId,
        public ?string $errorCode,
        public int $httpStatus,
        public string $logLevel,
        public array $sanitizedContext,
        public array $reportersRun,
    ) {}
}
