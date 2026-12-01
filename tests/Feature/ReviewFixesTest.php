<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\ErrorHandler;
use Isaidgitmenow\LaravelErrors\ErrorsServiceProvider;
use Isaidgitmenow\LaravelErrors\Events\ExceptionReported;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException;
use Isaidgitmenow\LaravelErrors\Facades\LaravelErrors;
use Isaidgitmenow\LaravelErrors\Renderers\InertiaRenderer;
use Isaidgitmenow\LaravelErrors\Renderers\WebRenderer;
use Isaidgitmenow\LaravelErrors\Reporters\RateLimitedReporter;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributeReader;
use Isaidgitmenow\LaravelErrors\Support\AttributeScanner;

// ---------------------------------------------------------------- fixtures

#[HttpCode(402)]
class RfPaymentException extends RuntimeException {}

class RfCardDeclinedException extends RfPaymentException {}

#[HttpCode(409)]
class RfOverridingChildException extends RfPaymentException {}

#[DontReport]
class RfQuietBaseException extends RuntimeException {}

class RfQuietChildException extends RfQuietBaseException {}

#[RateLimit(max: 5, intervalInMinutes: 1)]
class RfRateLimitedException extends RuntimeException {}

class RfThrowingReporter implements ErrorReporterInterface
{
    public static int $calls = 0;

    public function shouldReport(Throwable $e): bool { return true; }

    public function report(Throwable $e): bool
    {
        self::$calls++;

        throw new LogicException('reporter failed');
    }
}

class RfOkReporter implements ErrorReporterInterface
{
    public static int $calls = 0;

    public function shouldReport(Throwable $e): bool { return true; }

    public function report(Throwable $e): bool { self::$calls++; return true; }
}

class RfMethodMaskedException extends RuntimeException
{
    /** @return array<string, string> */
    #[WithContext(sensitive: ['account_no' => 'last4'])]
    public function bankInfo(): array
    {
        return ['account_no' => 'RO49AAAA1B31007593840000', 'bank' => 'ING'];
    }
}

#[WithContext]
class RfBareContextException extends RuntimeException
{
    public string $password = 'hunter2';
}

#[WithContext(['entityId', 'token'], sensitive: ['token' => 'last4'])]
class RfListedContextException extends RuntimeException
{
    public function __construct(
        public readonly int $entityId,
        public readonly string $token,
        public readonly string $notListed = 'secret',
    ) {
        parent::__construct('listed context');
    }
}

class RfTwoMethodsException extends RuntimeException
{
    /** @return array<string, string> */
    #[WithContext(sensitive: ['id' => 'last4'])]
    public function a(): array { return ['id' => 'card-12345678']; }

    /** @return array<string, string> */
    #[WithContext]
    public function b(): array { return ['order' => 'order-123']; }
}

// ---------------------------------------------------------------- 1. production boot

describe('AttributeCache in production without bootstrap/cache/errors.php', function () {
    beforeEach(function () {
        $this->originalArgv = $_SERVER['argv'] ?? [];
        $this->cacheFile    = $this->app->bootstrapPath('cache/errors.php');
        File::delete($this->cacheFile);
        $this->app->detectEnvironment(fn () => 'production');

        $this->makeCache = fn () => new AttributeCache(
            app:     $this->app,
            reader:  new AttributeReader(),
            scanner: new AttributeScanner(new AttributeReader()),
            store:   Cache::store(),
            config:  ['integrate_with_laravel' => ['map_http_code' => true], 'scan_paths' => []],
        );
    });

    afterEach(function () {
        $_SERVER['argv'] = $this->originalArgv;
        $this->app->detectEnvironment(fn () => 'testing');
        (fn () => $this->isRunningInConsole = null)->call($this->app);
    });

    it('does not throw for the commands that build the cache', function (string $command) {
        $_SERVER['argv'] = ['artisan', $command];

        expect(($this->makeCache)()->all())->toBe([]);
    })->with(['errors:cache', 'optimize', 'package:discover', 'config:cache']);

    it('still fails fast for other console processes (queue workers, Octane, schedule)', function () {
        $_SERVER['argv'] = ['artisan', 'queue:work'];

        expect(fn () => ($this->makeCache)()->all())->toThrow(InvalidConfigurationException::class, 'is missing');
    });

    it('still fails fast for HTTP requests', function () {
        (fn () => $this->isRunningInConsole = false)->call($this->app);

        expect(fn () => ($this->makeCache)()->all())->toThrow(InvalidConfigurationException::class, 'is missing');
    });
});

// ---------------------------------------------------------------- 2. view namespace

describe('package view namespace', function () {
    it('registers laravel-errors:: without help from the test', function () {
        expect(view()->exists('laravel-errors::error'))->toBeTrue();
    });

    it('does not register the package views under Laravel\'s errors:: namespace', function () {
        $hints   = view()->getFinder()->getHints()['errors'] ?? [];
        $ourPath = realpath(__DIR__ . '/../../resources/views');

        expect(array_map('realpath', $hints))->not->toContain($ourPath);
    });

    it('renders the package page for an attributed exception and escapes the message once', function () {
        $response = (new WebRenderer(['web_renderer' => ['prefer_laravel_views' => false]]))->render(new RfPaymentException('Tom & Jerry'), Request::create('/'));

        expect($response?->getStatusCode())->toBe(402)
            ->and($response?->getContent())->toContain('<p>Tom &amp; Jerry</p>')
            ->and($response?->getContent())->not->toContain('&amp;amp;');
    });
});

describe('upgrade: views published under the old errors namespace', function () {
    it('keeps using a customised resources/views/vendor/errors/error.blade.php', function () {
        $dir = $this->app->resourcePath('views/vendor/errors');
        File::ensureDirectoryExists($dir);
        file_put_contents("{$dir}/error.blade.php", 'legacy-custom-page');

        try {
            $this->refreshApplication();

            expect(view('laravel-errors::error', ['status' => 500, 'message' => 'x'])->render())->toBe('legacy-custom-page');
        } finally {
            File::deleteDirectory($dir);
        }
    });
});

// ---------------------------------------------------------------- 3. reporters

describe('RateLimitedReporter', function () {
    it('calls a throwing inner reporter only once and lets its exception surface', function () {
        Cache::flush();
        ExceptionInspector::flushCache();
        RfThrowingReporter::$calls = 0;

        $reporter = new RateLimitedReporter(new RfThrowingReporter());

        expect(fn () => $reporter->report(new RfRateLimitedException('boom')))->toThrow(LogicException::class, 'reporter failed')
            ->and(RfThrowingReporter::$calls)->toBe(1);
    });
});

describe('ErrorManager reporter isolation', function () {
    it('keeps running the next reporters and dispatches ExceptionReported when one reporter throws', function () {
        RfThrowingReporter::$calls = 0;
        RfOkReporter::$calls       = 0;
        config()->set('errors.reporters', [RfThrowingReporter::class, RfOkReporter::class]);
        $reported = null;
        app('events')->listen(ExceptionReported::class, function (ExceptionReported $e) use (&$reported) {
            $reported = $e;
        });

        app(ErrorManagerInterface::class)->report(new RuntimeException('x'));

        expect(RfThrowingReporter::$calls)->toBe(1)
            ->and(RfOkReporter::$calls)->toBe(1)
            ->and($reported?->reportersRun)->toBe([RfOkReporter::class]);
    });
});

// ---------------------------------------------------------------- 4. renderJsonWhen in debug mode

describe('debug-mode Ignition decision', function () {
    it('passes the real exception to renderJsonWhen() callbacks', function () {
        config()->set('app.debug', true);
        $seen = null;
        LaravelErrors::renderJsonWhen(function (Request $request, Throwable $e) use (&$seen) {
            $seen = $e::class;

            return null;
        });

        app(ErrorManagerInterface::class)->render(new DomainException('x'), Request::create('/'));

        expect($seen)->toBe(DomainException::class);
    });
});

// ---------------------------------------------------------------- 6. inheritance

describe('attribute inheritance', function () {
    beforeEach(fn () => ExceptionInspector::flushCache());

    it('applies a parent #[HttpCode] to subclasses', function () {
        expect(ExceptionInspector::httpCode(new RfCardDeclinedException()))->toBe(402)
            ->and(ExceptionInspector::logLevel(new RfCardDeclinedException()))->toBe('warning');
    });

    it('lets the closest class win', function () {
        expect(ExceptionInspector::httpCode(new RfOverridingChildException()))->toBe(409);
    });

    it('applies a parent #[DontReport] to subclasses, like Laravel\'s dontReport()', function () {
        expect(ExceptionInspector::shouldNotReport(new RfQuietChildException()))->toBeTrue();
    });

    it('registers subclasses before parents so the closest #[LogAs] wins in Laravel\'s own log line', function () {
        $dir    = sys_get_temp_dir() . '/laravel-errors-levels-' . uniqid();
        $suffix = uniqid();
        File::ensureDirectoryExists($dir);
        // The parent sorts alphabetically BEFORE the child: the order that used to break.
        file_put_contents("{$dir}/LvPayment{$suffix}.php", <<<PHP
            <?php
            namespace LevelFixtures;
            #[\\Isaidgitmenow\\LaravelErrors\\Attributes\\LogAs('critical')]
            class LvPayment{$suffix} extends \\RuntimeException {}
            PHP);
        file_put_contents("{$dir}/LvPaymentRetry{$suffix}.php", <<<PHP
            <?php
            namespace LevelFixtures;
            #[\\Isaidgitmenow\\LaravelErrors\\Attributes\\LogAs('info')]
            class LvPaymentRetry{$suffix} extends LvPayment{$suffix} {}
            PHP);
        require_once "{$dir}/LvPayment{$suffix}.php";
        require_once "{$dir}/LvPaymentRetry{$suffix}.php";

        try {
            config()->set('errors.scan_paths', [$dir]);
            $this->app->forgetInstance(AttributeCache::class);

            $handler = $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class);
            ErrorHandler::handle(new \Illuminate\Foundation\Configuration\Exceptions($handler));

            $child = "LevelFixtures\\LvPaymentRetry{$suffix}";
            $level = (fn (Throwable $e) => $this->mapLogLevel($e))->call($handler, new $child());

            expect($level)->toBe('info');
        } finally {
            File::deleteDirectory($dir);
        }
    });

    it('invalidates the non-production scan memo when a parent class file changes', function () {
        $mtimes = (fn (array $c) => self::ancestorMtimes($c))->bindTo(null, AttributeCache::class);
        $fresh  = (fn (array $a) => self::fresh($a))->bindTo(null, AttributeCache::class);

        $ancestors = $mtimes([RfCardDeclinedException::class]);
        $parent    = (string) (new ReflectionClass(RfPaymentException::class))->getFileName();

        expect($ancestors)->toHaveKey($parent)
            ->and($fresh($ancestors))->toBeTrue()
            ->and($fresh([$parent => $ancestors[$parent] - 10]))->toBeFalse();
    });
});

// ---------------------------------------------------------------- 7 + 9. WithContext

describe('#[WithContext]', function () {
    beforeEach(fn () => ExceptionInspector::flushCache());

    it('applies sensitive masks declared on a method-level attribute', function () {
        $ctx = ExceptionInspector::context(new RfMethodMaskedException());

        expect($ctx['account_no'])->toBe('****0000')
            ->and($ctx['bank'])->toBe('ING');
    });

    it('applies a method-level mask only to the keys returned by that method', function () {
        expect(ExceptionInspector::context(new RfTwoMethodsException()))
            ->toBe(['id' => '****5678', 'order' => 'order-123']);
    });

    it('never captures properties that are not listed (no automatic capture)', function () {
        expect(ExceptionInspector::context(new RfBareContextException()))->toBe([]);
    });

    it('captures only the listed properties and applies class-level masks to them', function () {
        expect(ExceptionInspector::context(new RfListedContextException(42, 'tok_abcdef1234')))
            ->toBe(['entityId' => 42, 'token' => '****1234']);
    });
});

// ---------------------------------------------------------------- 8. doctor / errors:cache

describe('invalid attributes', function () {
    beforeEach(function () {
        $this->fixtureDir = sys_get_temp_dir() . '/laravel-errors-doctor-' . uniqid();
        $this->cacheFile  = $this->app->bootstrapPath('cache/errors.php');
        File::ensureDirectoryExists($this->fixtureDir);
        File::delete($this->cacheFile);
        config()->set('errors.scan_paths', [$this->fixtureDir]);

        $class = 'RfInvalidHttpCode' . uniqid();
        $file  = "{$this->fixtureDir}/{$class}.php";
        file_put_contents($file, <<<PHP
            <?php
            namespace DoctorFixtures;
            #[\\Isaidgitmenow\\LaravelErrors\\Attributes\\HttpCode(200)]
            class {$class} extends \\RuntimeException {}
            PHP);
        require_once $file;
    });

    afterEach(function () {
        File::deleteDirectory($this->fixtureDir);
        File::delete($this->cacheFile);
    });

    it('are reported as errors by errors:doctor', function () {
        $this->artisan('errors:doctor')
            ->expectsOutputToContain('Invalid attribute')
            ->assertFailed();
    });

    it('make errors:cache refuse to write the cache', function () {
        $this->artisan('errors:cache')
            ->expectsOutputToContain('Invalid attribute')
            ->assertFailed();

        expect(file_exists($this->cacheFile))->toBeFalse();
    });
});

// ---------------------------------------------------------------- 10. settings that did nothing

describe('documented settings', function () {
    it('calls errors.metrics with every ExceptionReported event', function () {
        $received = null;
        config()->set('errors.metrics', function (ExceptionReported $event) use (&$received) {
            $received = $event;
        });

        app(ErrorManagerInterface::class)->report(new RuntimeException('metric me'));

        expect($received)->toBeInstanceOf(ExceptionReported::class)
            ->and($received?->exception->getMessage())->toBe('metric me');
    });

    it('does not let a failing metrics callable stop the app\'s own listeners', function () {
        config()->set('errors.metrics', function () {
            throw new RuntimeException('statsd down');
        });
        $appListenerRan = false;
        app('events')->listen(ExceptionReported::class, function () use (&$appListenerRan) {
            $appListenerRan = true;
        });

        app(ErrorManagerInterface::class)->report(new RuntimeException('x'));

        expect($appListenerRan)->toBeTrue();
    });

    it('honours web_renderer.prefer_laravel_views = false', function () {
        $dir = sys_get_temp_dir() . '/laravel-errors-views-' . uniqid();
        File::ensureDirectoryExists($dir);
        file_put_contents("{$dir}/402.blade.php", 'laravel-view');
        view()->addNamespace('errors', $dir);

        try {
            $request = Request::create('/');
            $e       = new RfPaymentException('pay');

            expect((new WebRenderer())->render($e, $request)?->getContent())->toBe('laravel-view')
                ->and((new WebRenderer(['web_renderer' => ['prefer_laravel_views' => false]]))->render($e, $request)?->getContent())
                ->toContain('<h1>402</h1>');
        } finally {
            File::deleteDirectory($dir);
        }
    });

    it('keeps booting with the deprecated inertia_mode respond and treats it as page', function () {
        config()->set('errors.inertia_mode', 'respond');
        $deprecations = [];
        set_error_handler(function (int $no, string $msg) use (&$deprecations) {
            $deprecations[] = $msg;

            return true;
        }, E_USER_DEPRECATED);

        try {
            (fn () => $this->validateConfiguration())->call(new ErrorsServiceProvider($this->app));
        } finally {
            restore_error_handler();
        }

        \Inertia\Inertia::flush();
        (new InertiaRenderer(['inertia_mode' => 'respond']))->render(new RfPaymentException('pay'), Request::create('/'));

        expect($deprecations)->toHaveCount(1)
            ->and($deprecations[0])->toContain("'respond' is deprecated")
            ->and(\Inertia\Inertia::$rendered['component'] ?? null)->toBe('ErrorPage');
    });

    it('rejects unknown inertia modes at boot', function () {
        config()->set('errors.inertia_mode', 'bogus');

        $validate = fn () => (fn () => $this->validateConfiguration())->call(new ErrorsServiceProvider($this->app));

        expect($validate)->toThrow(InvalidConfigurationException::class, 'inertia_mode');
    });
});
