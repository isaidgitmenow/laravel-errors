<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Console\Concerns;

/**
 * Shared stub-building logic for make:error and ddd:error commands.
 *
 * Extracted to avoid code duplication between MakeExceptionCommand
 * and MakeDddErrorCommand (DRY / SRP).
 */
trait BuildsErrorStubs
{
    /**
     * Build the stub contents with all replacements applied.
     * N-07: Accepts validated http, channels, envs — no longer reads options directly.
     *
     * @param list<string> $channels
     * @param list<string> $envs
     */
    private function buildStub(
        string $namespace,
        string $class,
        int $http = 500,
        array $channels = [],
        array $envs = [],
        bool $dontReport = false,
        bool $isMonitored = false
    ): string {
        $stub = $this->files->get($this->stubPath());

        $useStatements = $this->buildUseStatements($http, $channels, $dontReport, $isMonitored);
        $attributes    = $this->buildAttributes($http, $channels, $envs, $dontReport, $isMonitored);
        $body          = $this->buildBody($isMonitored);

        $contents = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ use_statements }}', '{{ class_attributes }}'],
            [$namespace, $class, $useStatements, $attributes],
            $stub,
        );

        if (str_contains($contents, '{{ body }}')) {
            return str_replace('{{ body }}', rtrim($body), $contents);
        }

        return str_replace("    //", rtrim($body), $contents);
    }

    /**
     * Build the `use` import statements based on options.
     *
     * @param list<string> $channels
     */
    private function buildUseStatements(int $http, array $channels, bool $dontReport = false, bool $isMonitored = false): string
    {
        $uses = [];

        if ($isMonitored) {
            $uses[] = 'use Throwable;';
        }

        if ($dontReport) {
            $uses[] = 'use Isaidgitmenow\\LaravelErrors\\Attributes\\DontReport;';
        }

        if ($http !== 500 || $isMonitored) {
            $uses[] = 'use Isaidgitmenow\\LaravelErrors\\Attributes\\HttpCode;';
        }

        if ($channels !== []) {
            $uses[] = 'use Isaidgitmenow\\LaravelErrors\\Attributes\\ReportTo;';
        }

        if ($isMonitored) {
            $uses[] = 'use Isaidgitmenow\\LaravelErrors\\Attributes\\RateLimit;';
            $uses[] = 'use Isaidgitmenow\\LaravelErrors\\Attributes\\WithContext;';
            $uses[] = 'use Isaidgitmenow\\LaravelErrors\\Attributes\\Sensitive;';
        }

        return empty($uses) ? '' : "\n" . implode("\n", $uses);
    }

    /**
     * Build the PHP 8 Attribute annotations for the class.
     * N-07: Uses var_export() for channel/env values instead of string concatenation
     * to prevent PHP injection through crafted --report / --report-env values.
     *
     * @param list<string> $channels
     * @param list<string> $envs
     */
    private function buildAttributes(int $http, array $channels, array $envs, bool $dontReport = false, bool $isMonitored = false): string
    {
        $lines = [];

        if ($http !== 500 || $isMonitored) {
            $lines[] = "#[HttpCode({$http})]";
        }

        if ($dontReport) {
            $lines[] = '#[DontReport] // Client error: safe for client, suppressed from Sentry/Slack';
        }

        if ($channels !== []) {
            $channelArgs = array_map(fn (string $v) => var_export($v, true), $channels);
            $envArgs     = array_map(fn (string $v) => var_export($v, true), $envs);

            if ($envs !== []) {
                $lines[] = count($channelArgs) === 1
                    ? "#[ReportTo({$channelArgs[0]}, environments: [" . implode(', ', $envArgs) . "])]"
                    : "#[ReportTo([" . implode(', ', $channelArgs) . "], environments: [" . implode(', ', $envArgs) . "])]";
            } else {
                $lines[] = count($channelArgs) === 1
                    ? "#[ReportTo({$channelArgs[0]})]"
                    : "#[ReportTo([" . implode(', ', $channelArgs) . "])]";
            }
        }

        if ($isMonitored) {
            $lines[] = '#[RateLimit(max: 5, intervalInMinutes: 1)] // Prevents alert floods';
            $lines[] = "#[WithContext(['entityId'])] // Only the public properties listed here are logged and reported";
        }

        // Blank line after the `use` block; the stub puts `class` right after the last attribute.
        return empty($lines) ? "\n" : "\n\n" . implode("\n", $lines);
    }

    private function buildBody(bool $isMonitored = false): string
    {
        if (! $isMonitored) {
            return <<<'PHP'
    public function __construct(
        // [1] Safe public message returned to the client / UI:
        string $message = 'The requested action could not be completed.',

        // [2] Add custom client-safe parameters here:
        // public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }

PHP;
        }

        return <<<'PHP'
    public function __construct(
        // [1] CONTEXT PARAMETERS:
        //     Public properties listed in #[WithContext([...])] above are sent to logs/Slack/Sentry.
        //     Add your custom parameters here, then list them in the attribute. Use #[Sensitive] to mask secrets:
        // public int $entityId,
        // #[Sensitive('last4')] public string $secretToken = '',

        // [2] SAFE PUBLIC MESSAGE:
        //     Message displayed to the client / UI response (masks internal server details):
        string $message = 'An unexpected error occurred.',

        // [3] INCOMING ERROR OBJECT ($previous):
        //     Pass the caught exception when wrapping inside catch (\Throwable $e):
        //     Usage: throw new self(message: '...', previous: $e);
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

PHP;
    }

    /**
     * Get the absolute path to the stub file, respecting user-published stubs.
     */
    private function stubPath(): string
    {
        $customStub = base_path('stubs/error.stub');

        return $this->files->exists($customStub)
            ? $customStub
            : __DIR__ . '/../../../stubs/error.stub';
    }
}
