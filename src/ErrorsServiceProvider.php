<?php
// file: src/ErrorsServiceProvider.php  — stare finală 3.0

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Isaidgitmenow\LaravelErrors\Console\Commands\CacheErrorsCommand;
use Isaidgitmenow\LaravelErrors\Console\Commands\ClearErrorsCacheCommand;
use Isaidgitmenow\LaravelErrors\Console\Commands\DoctorCommand;
use Isaidgitmenow\LaravelErrors\Console\Commands\ListErrorsCommand;
use Isaidgitmenow\LaravelErrors\Console\Commands\MakeDddErrorCommand;
use Isaidgitmenow\LaravelErrors\Console\Commands\MakeExceptionCommand;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributedExceptionMapper;
use Isaidgitmenow\LaravelErrors\Support\CallableResolver;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\ErrorIdentity;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class ErrorsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-errors')
            ->hasConfigFile('errors')
            // Namespace explicit: implicit spatie folosește shortName() = 'errors', care acoperă namespace-ul errors:: al Laravel
            // și nu se potrivește cu 'laravel-errors::error' căutat de WebRenderer.
            ->hasViews('laravel-errors')
            ->hasMigration('create_error_audit_log_table')
            ->hasMigration('add_retention_to_error_audit_log_table')
            ->hasCommands(
                MakeExceptionCommand::class,
                MakeDddErrorCommand::class,
                CacheErrorsCommand::class,
                ClearErrorsCacheCommand::class,
                DoctorCommand::class,
                ListErrorsCommand::class,
            );
    }

    public function register(): void
    {
        parent::register();

        // WP-09: hook-ul Livewire trebuie să existe ÎNAINTE ca Livewire să-și booteze registry-ul.
        // Registry-ul e static: în teste, register() rulează per instanță de aplicație → guard static contra dublării.
        static $hookRegistered = false;
        if (! $hookRegistered && class_exists(\Livewire\ComponentHookRegistry::class)) {
            \Livewire\ComponentHookRegistry::register(Integrations\Livewire\ExceptionHook::class);
            $hookRegistered = true;
        }
    }

    public function packageRegistered(): void
    {
        $config = fn ($app): array => (array) $app['config']->get('errors', []);

        $this->app->singleton(ErrorManagerInterface::class, fn ($app) => new ErrorManager(
            config: $app[Repository::class],
            events: $app[Dispatcher::class],
        ));
        $this->app->alias(ErrorManagerInterface::class, ErrorManager::class);

        // errors.audit.enabled: AuditReporter intră în pipeline fără a fi adăugat manual în errors.reporters.
        $this->app->extend(ErrorManagerInterface::class, function (ErrorManagerInterface $manager, $app) use ($config) {
            $c = $config($app);
            if (($c['audit']['enabled'] ?? false) && ! in_array(Reporters\AuditReporter::class, (array) ($c['reporters'] ?? []), true)) {
                $manager->addReporter(Reporters\AuditReporter::class);
            }

            return $manager;
        });

        $this->app->singleton(AttributeCache::class, fn ($app) => new AttributeCache(
            app:     $app,
            reader:  $app->make(Support\AttributeReader::class),
            scanner: $app->make(Support\AttributeScanner::class),
            store:   $app['cache']->store(),
            config:  $config($app),
        ));
        $this->app->singleton(HandlerSlots::class, fn ($app) => new HandlerSlots($app[Repository::class], $app[Dispatcher::class]));
        $this->app->singleton(AttributedExceptionMapper::class, fn ($app) => new AttributedExceptionMapper($app[Repository::class]));

        $this->app->singleton(Reporters\AuditReporter::class, fn ($app) => new Reporters\AuditReporter(
            $app->make(Audit\AuditSinkFactory::class)->make((array) ($config($app)['audit'] ?? [])),
        ));

        // bind(), nu singleton(): se re-rezolvă la fiecare utilizare, deci config-ul e citit proaspăt (F-21) fără Repository.
        foreach ([
            Renderers\ApiRenderer::class, Renderers\LivewireRenderer::class, Renderers\FilamentRenderer::class,
            Renderers\InertiaRenderer::class, Renderers\WebRenderer::class, Renderers\ValidationProblemRenderer::class,
            Reporters\LogReporter::class, Reporters\DebugbarReporter::class, Reporters\XdebugReporter::class,
            Support\ProblemDetailsFormatter::class,
        ] as $class) {
            $this->app->bind($class, fn ($app) => new $class($config($app)));
        }
    }

    public function packageBooted(): void
    {
        $this->validateConfiguration();

        // Încălzire: o eroare de cache (lipsă/stale în producție) trebuie să iasă AICI, nu în afterResolving(Handler),
        // unde ar înlocui excepția reală pe care Laravel o tratează.
        if (in_array(true, (array) ($this->errorsConfig()['integrate_with_laravel'] ?? []), true)) {
            $this->app->make(AttributeCache::class)->all();
        }

        // optimizes() is available since illuminate/support 11.27
        if (method_exists($this, 'optimizes')) {
            $this->optimizes(optimize: 'errors:cache', clear: 'errors:clear', key: 'errors');
        }

        $events = $this->app->make(Dispatcher::class);

        // Golire per unitate de lucru. WeakMap-urile se golesc singure, dar cache-ul runtime al claselor vendor
        // și wrapper-ele memoizate merită golite pe granițe de request/job.
        $flush = static function (): void {
            ExceptionInspector::flushCache();
            ErrorIdentity::flush();
            app(AttributedExceptionMapper::class)->flush();
        };
        if (class_exists(\Laravel\Octane\Events\RequestTerminated::class)) {
            $events->listen(\Laravel\Octane\Events\RequestTerminated::class, $flush);
        }
        // NU pe JobExceptionOccurred / JobFailed: Worker le declanșează ÎNAINTE de $exceptions->report($e), iar golirea
        // ar schimba error_id-ul și wrapper-ul memoizat (dontReportDuplicates n-ar mai recunoaște excepția).
        // JobProcessing golește starea jobului anterior, oricum s-ar fi terminat; JobProcessed — după succes.
        // NU pentru joburile sincrone (dispatch_sync, conexiunea sync): rulează în request, eventual între report și
        // render, iar golirea ar da răspunsului alt error_id decât cel din log.
        $events->listen([JobProcessing::class, JobProcessed::class], static function (JobProcessing|JobProcessed $event) use ($flush): void {
            if (! $event->job instanceof SyncJob) {
                $flush();
            }
        });

        // errors.metrics: callable-ul primește fiecare ExceptionReported. Rezolvat la fiecare eveniment (config proaspăt, F-21).
        // try/catch AICI, nu doar în ErrorManager::dispatch(): Dispatcher-ul se oprește la primul listener care aruncă,
        // deci un backend de metrici căzut ar opri și listener-ele aplicației înregistrate după noi.
        $events->listen(Events\ExceptionReported::class, function (Events\ExceptionReported $event): void {
            try {
                $metrics = CallableResolver::resolve($this->app->make(Repository::class)->get('errors.metrics'), 'metrics');
                if ($metrics !== null) {
                    $metrics($event);
                }
            } catch (\Throwable $failure) {
                CriticalLog::once('laravel-errors metrics callable failed', $failure, ['for' => $event->exception::class]);
            }
        });

        // Upgrade: până la 3.0 view-ul se publica în resources/views/vendor/errors (namespace-ul implicit spatie).
        // O personalizare existentă acolo trebuie să câștige în continuare, înaintea view-ului din pachet.
        $legacyViews = $this->app->resourcePath('views/vendor/errors');
        if (is_file($legacyViews . '/error.blade.php') && ! is_dir($this->app->resourcePath('views/vendor/laravel-errors'))) {
            $this->callAfterResolving('view', static fn ($view) => $view->prependNamespace('laravel-errors', $legacyViews));
        }

        if (class_exists(\Sentry\SentrySdk::class) && $this->app->bound(\Sentry\State\HubInterface::class)) {
            \Sentry\State\Scope::addGlobalEventProcessor($this->app->make(Integrations\Sentry\AttributesEventProcessor::class));
        }
    }

    /** @return array<string, mixed> */
    private function errorsConfig(): array
    {
        return (array) $this->app->make(Repository::class)->get('errors', []);
    }

    /** §1.2 regula 3: erorile de configurare explodează la boot, nu tac în producție. */
    private function validateConfiguration(): void
    {
        $c = $this->errorsConfig();

        $enum = static function (string $key, mixed $value, array $allowed): void {
            if (! in_array($value, $allowed, true)) {
                throw new InvalidConfigurationException(
                    "errors.{$key} must be one of [" . implode(', ', $allowed) . "], got [" . var_export($value, true) . '].'
                );
            }
        };

        if (($c['inertia_mode'] ?? 'page') === 'props') {
            throw new InvalidConfigurationException(
                "errors.inertia_mode 'props' was removed in 2.0: Inertia::share() does not survive a redirect, so the error was silently lost. Use 'page' or 'flash'."
            );
        }
        if (($c['inertia_mode'] ?? 'page') === 'respond') {
            // Acceptat până la 3.0 fără să facă ceva. Nu oprim boot-ul la upgrade: se comportă ca 'page' + depreciere.
            @trigger_error(
                "errors.inertia_mode 'respond' is deprecated and behaves like 'page'. Set it to 'page' or 'flash'.",
                E_USER_DEPRECATED,
            );
        }
        $enum('inertia_mode', $c['inertia_mode'] ?? 'page', ['page', 'flash', 'redirect', 'respond']);
        $enum('expose_messages', $c['expose_messages'] ?? 'attributed', ['attributed', 'always', 'never']);
        $enum('livewire_mode', $c['livewire_mode'] ?? 'hook', ['hook', 'json']);

        foreach (['json_formatter', 'livewire_handler', 'filament_handler', 'metrics'] as $key) {
            CallableResolver::resolve($c[$key] ?? null, $key);   // aruncă dacă e class-string neinvokabil
        }

        // ErrorManager sare tăcut peste clasele care nu implementează contractul: o greșeală de config ar dezactiva
        // un renderer/reporter fără niciun semn. Verificăm aici, fără a instanția nimic.
        foreach ((array) ($c['contexts'] ?? []) as $detector => $renderer) {
            if (! class_exists((string) $detector) || ! is_string($renderer) || ! class_exists($renderer)) {
                throw new InvalidConfigurationException("errors.contexts: [{$detector} => " . (is_string($renderer) ? $renderer : get_debug_type($renderer)) . '] references a missing class.');
            }
            if (! is_subclass_of((string) $detector, Contracts\ContextDetectorInterface::class)) {
                throw new InvalidConfigurationException("errors.contexts: [{$detector}] must implement " . Contracts\ContextDetectorInterface::class . '.');
            }
            if (! is_subclass_of($renderer, Contracts\ExceptionRendererInterface::class)) {
                throw new InvalidConfigurationException("errors.contexts: [{$renderer}] must implement " . Contracts\ExceptionRendererInterface::class . '.');
            }
        }
        foreach ((array) ($c['reporters'] ?? []) as $reporter) {
            if (! is_string($reporter) || ! class_exists($reporter)) {
                throw new InvalidConfigurationException('errors.reporters: [' . (is_string($reporter) ? $reporter : get_debug_type($reporter)) . '] does not exist.');
            }
            if (! is_subclass_of($reporter, Contracts\ErrorReporterInterface::class)) {
                throw new InvalidConfigurationException("errors.reporters: [{$reporter}] must implement " . Contracts\ErrorReporterInterface::class . '.');
            }
        }

        $this->validateAuditConfiguration((array) ($c['audit'] ?? []));
    }

    /**
     * errors.audit.enabled: sink-urile sunt construite leneș (la primul report), deci o greșeală ar ieși abia în calea
     * de eroare — și fără sink, niciun rând de audit. Același set de reguli ca AuditSinkFactory, fără instanțiere.
     *
     * @param array<string, mixed> $audit
     */
    private function validateAuditConfiguration(array $audit): void
    {
        if (! ($audit['enabled'] ?? false)) {
            return;
        }

        $names = array_values(array_filter((array) (($audit['sinks'] ?? []) ?: ($audit['sink'] ?? []))));
        if ($names === []) {
            throw new InvalidConfigurationException('errors.audit is enabled but no sink is configured (errors.audit.sink / errors.audit.sinks).');
        }

        foreach ($names as $name) {
            if ($name === 'database') {
                $connection = $audit['connection'] ?? null;
                if ($connection !== null && $connection !== ''
                    && ! array_key_exists((string) $connection, (array) $this->app->make(Repository::class)->get('database.connections', []))) {
                    throw new InvalidConfigurationException("errors.audit.connection: [{$connection}] is not defined in database.connections.");
                }
                continue;
            }
            if ($name === 'log_channel') {
                $channel = (string) ($audit['log_channel'] ?? 'audit');
                // LogManager ar cădea TĂCUT pe emergency logger: rândurile de audit ar ajunge în laravel.log.
                if (! array_key_exists($channel, (array) $this->app->make(Repository::class)->get('logging.channels', []))) {
                    throw new InvalidConfigurationException("errors.audit.log_channel: [{$channel}] is not defined in logging.channels.");
                }
                continue;
            }
            if (! is_string($name) || ! class_exists($name) || ! is_subclass_of($name, Contracts\AuditSink::class)) {
                throw new InvalidConfigurationException(
                    'errors.audit: sink [' . (is_string($name) ? $name : get_debug_type($name)) . "] must be 'database', 'log_channel' or a class implementing " . Contracts\AuditSink::class . '.'
                );
            }
        }
    }
}
