<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Isaidgitmenow\LaravelErrors\Console\Concerns\BuildsErrorStubs;
use Isaidgitmenow\LaravelErrors\Console\Concerns\ValidatesErrorInput;

/**
 * Artisan command to generate a decorated exception class inside a DDD domain module.
 *
 * Requires the `tey/laravel-ddd` package at runtime; fails gracefully if absent.
 *
 * Usage:
 *   php artisan ddd:error PaymentFailed --domain=Invoicing
 *   php artisan ddd:error Invoicing:PaymentFailed
 *   php artisan ddd:error Invoicing:PaymentFailed --http=402 --report=slack
 */
class MakeDddErrorCommand extends Command
{
    use BuildsErrorStubs;
    use ValidatesErrorInput;

    /**
     * When non-null, overrides the runtime availability check.
     * Use `MakeDddErrorCommand::fake()` / `::unfake()` in tests.
     *
     * @internal
     */
    private static ?bool $fakeAvailable = null;

    /** Force the command to behave as if laravel-ddd IS available (test helper). */
    public static function fake(): void
    {
        self::$fakeAvailable = true;
    }

    /** Force the command to behave as if laravel-ddd is NOT available (test helper). */
    public static function fakeUnavailable(): void
    {
        self::$fakeAvailable = false;
    }

    /** Restore real runtime availability detection. */
    public static function unfake(): void
    {
        self::$fakeAvailable = null;
    }

    protected $signature = 'ddd:error
                            {name : Exception name or shorthand "Domain:ClassName" (e.g. Invoicing:PaymentFailed)}
                            {--domain= : The domain name (overrides shorthand prefix)}
                            {--type= : The error type archetype: "simple" (4xx + DontReport) or "monitored" (5xx + ReportTo + RateLimit + Context)}
                            {--http=500 : The HTTP status code for #[HttpCode]}
                            {--report= : The reporting channel(s) for #[ReportTo], comma-separated}
                            {--report-env= : Restrict #[ReportTo] to these environments, comma-separated (not --env, which is the global Artisan option)}
                            {--dont-report : Explicitly add #[DontReport] attribute}';

    protected $description = 'Generate a new decorated exception class inside a DDD domain module';

    public function __construct(private readonly Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! $this->isLaravelDddAvailable()) {
            $this->components->error(
                'The [lunarstorm/laravel-ddd] package is required to use [ddd:error]. ' .
                'Install it with: composer require lunarstorm/laravel-ddd'
            );

            return self::FAILURE;
        }

        [$domain, $class] = $this->parseDomainAndClass();

        try {
            $class = $this->validatedSegment($class, 'exception class name');
            if ($domain) {
                $domain = $this->validatedSegment($domain, 'domain');
            }
            $type         = $this->validatedType($this->option('type'));
            $explicitHttp = $this->input->hasParameterOption('--http');
            $rawHttp      = $this->option('http');

            if ($type === 'simple' && ! $explicitHttp) {
                $rawHttp = 400;
            }

            $http         = $this->validatedHttp($rawHttp);
            $dontReport   = (bool) $this->option('dont-report') || $type === 'simple';
            $isMonitored  = $type === 'monitored';

            $channels = $this->option('report') ? $this->validatedList((string) $this->option('report'), 'report channel') : [];
            $envs     = $this->option('report-env') ? $this->validatedList((string) $this->option('report-env'), 'environment') : [];
        } catch (\InvalidArgumentException $ex) {
            $this->components->error($ex->getMessage());
            return self::FAILURE;
        }

        if (! $domain) {
            $this->components->error(
                'A domain name is required. Use [--domain=MyDomain] or the shorthand [Domain:ClassName].'
            );

            return self::FAILURE;
        }

        $namespace  = $this->resolveDomainNamespace($domain);
        $targetPath = $this->resolveDomainPath($domain, $class);

        if ($this->files->exists($targetPath)) {
            $this->components->error("Exception [{$class}] already exists in domain [{$domain}].");

            return self::FAILURE;
        }

        try {
            $this->assertWithinBase($targetPath, base_path());
        } catch (\InvalidArgumentException $ex) {
            $this->components->error($ex->getMessage());
            return self::FAILURE;
        }

        $this->warnAboutGlobalEnvOption();

        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put(
            $targetPath,
            $this->buildStub($namespace, $class, $http, $channels, $envs, $dontReport, $isMonitored)
        );

        $this->components->info("Exception [{$class}] created in domain [{$domain}].");
        $this->components->twoColumnDetail('File', $targetPath);

        return self::SUCCESS;
    }

    // -------------------------------------------------------------------------
    // Parsing
    // -------------------------------------------------------------------------

    /**
     * Parse the domain name and bare class name from the `name` argument and
     * the optional `--domain` flag.
     *
     * Shorthand format:  `Invoicing:PaymentFailed`  →  domain=Invoicing, class=PaymentFailed
     * Flag format:       `PaymentFailed --domain=Invoicing`  →  same result
     *
     * @return array{string|null, string}
     */
    private function parseDomainAndClass(): array
    {
        $raw = $this->argument('name');

        if (Str::contains($raw, ':')) {
            [$domain, $class] = explode(':', $raw, 2);
        } else {
            $domain = null;
            $class  = $raw;
        }

        // --domain flag takes precedence over shorthand prefix
        $domainOption = $this->option('domain');
        if ($domainOption) {
            $domain = $domainOption;
        }

        return [$domain ?: null, $class];
    }

    // -------------------------------------------------------------------------
    // Path / Namespace Resolution (reads ddd.php config with fallback)
    // -------------------------------------------------------------------------

    /**
     * Resolve the fully-qualified namespace for the Exceptions sub-directory of
     * the given domain, honouring `config('ddd.domain_namespace')`.
     */
    private function resolveDomainNamespace(string $domain): string
    {
        $baseNamespace = rtrim((string) config('ddd.domain_namespace', 'Domain'), '\\');

        return "{$baseNamespace}\\{$domain}\\Exceptions";
    }

    /**
     * Resolve the absolute filesystem path for the generated file, honouring
     * `config('ddd.domain_path')`.
     */
    private function resolveDomainPath(string $domain, string $class): string
    {
        $domainPath = rtrim((string) config('ddd.domain_path', 'src/Domain'), '/\\');
        $relative   = "{$domainPath}/{$domain}/Exceptions/{$class}.php";

        // Relative paths are relative to the application root (base_path()). An absolute domain_path is used as is —
        // the same rule AttributeScanner applies when it adds the DDD paths to the scan; base_path() would mangle it.
        $absolute = str_starts_with($domainPath, '/') || str_starts_with($domainPath, '\\')
            || (bool) preg_match('~^[A-Za-z]:[\\\\/]~', $domainPath);

        return $absolute ? $relative : base_path($relative);
    }

    // -------------------------------------------------------------------------
    // Runtime dependency check
    // -------------------------------------------------------------------------

    /**
     * Check whether the tey/laravel-ddd package is available at runtime.
     * This avoids a hard composer dependency while still failing gracefully.
     */
    protected function isLaravelDddAvailable(): bool
    {
        if (self::$fakeAvailable !== null) {
            return self::$fakeAvailable;
        }

        // The canonical class shipped by tey/laravel-ddd
        return class_exists(\Lunarstorm\LaravelDDD\LaravelDDD::class)
            || class_exists(\Tey\LaravelDDD\LaravelDDDServiceProvider::class);
    }
}
