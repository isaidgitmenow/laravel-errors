<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Isaidgitmenow\LaravelErrors\ErrorHandler;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Exceptions\CriticalAttributedHttpException;
use Isaidgitmenow\LaravelErrors\Exceptions\SuppressedAttributedHttpException;
use Isaidgitmenow\LaravelErrors\Exceptions\WarningAttributedHttpException;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributedExceptionMapper;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\AuditedQuietChildException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\AuditedQuietException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\AuditedThrottledException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CodedException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CodedValidationException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CriticalLevelException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\DelegatingException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedCardDeclinedException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedConflictException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedNotFoundException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedPaymentException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedShouldntReportException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\ProtectedReportException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\QuietMappedException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\QuietParentException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\QuietPlainException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\QuietResponsableException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\ResponsableException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\ThrottledException;

/**
 * Wires the package into the real Laravel handler, like `->withExceptions(fn ($e) => ErrorHandler::handle($e))`,
 * with the given integrate_with_laravel flags, and scans the fixture exceptions.
 *
 * @param array<string, bool>  $flags
 * @param array<string, mixed> $config
 * @param (Closure(ExceptionHandler): void)|null $before
 */
function wireHandler(array $flags = [], array $config = [], ?Closure $before = null): ExceptionHandler
{
    config()->set('errors.scan_paths', [dirname(__DIR__) . '/Fixtures/Exceptions']);
    config()->set('errors.integrate_with_laravel', $flags + ['map_http_code' => false, 'dont_report' => false, 'json_decision' => false]);
    foreach ($config as $key => $value) {
        config()->set("errors.{$key}", $value);
    }

    app()->forgetInstance(AttributeCache::class);
    app(AttributedExceptionMapper::class)->flush();
    ExceptionInspector::flushCache();

    $handler = app(ExceptionHandler::class);
    if ($before !== null) {
        $before($handler);   // app hooks registered BEFORE ErrorHandler::handle()
    }
    ErrorHandler::handle(new Exceptions($handler));

    return $handler;
}

/** Calls a protected method of Laravel's handler. */
function handlerCall(ExceptionHandler $handler, string $method, mixed ...$args): mixed
{
    return (fn () => $this->{$method}(...$args))->call($handler);
}

// ------------------------------------------------------------------------------------------------ map_http_code

describe('integrate_with_laravel.map_http_code', function () {
    beforeEach(fn () => $this->handler = wireHandler(['map_http_code' => true]));

    it('maps an attributed exception to an HTTP exception carrying status, public message and headers', function () {
        $original = new MappedPaymentException('Card declined');
        $mapped   = handlerCall($this->handler, 'mapException', $original);

        expect($mapped)->toBeInstanceOf(WarningAttributedHttpException::class)
            ->and($mapped->getStatusCode())->toBe(402)
            ->and($mapped->getMessage())->toBe('Card declined')
            ->and($mapped->getHeaders())->toBe(['Retry-After' => '30'])
            ->and($mapped->original())->toBe($original)
            ->and($mapped->getPrevious())->toBe($original);
    });

    it('returns the same wrapper when Laravel maps the exception twice (report + render)', function () {
        $original = new MappedPaymentException('x');

        expect(handlerCall($this->handler, 'mapException', $original))
            ->toBe(handlerCall($this->handler, 'mapException', $original));
    });

    it('maps subclasses through the parent registration, with the inherited attributes', function () {
        $mapped = handlerCall($this->handler, 'mapException', new MappedCardDeclinedException('x'));

        expect($mapped)->toBeInstanceOf(AttributedHttpException::class)
            ->and($mapped->getStatusCode())->toBe(402);
    });

    it('uses the suppressed wrapper for #[DontReport] so Laravel does not report it', function () {
        $e = new QuietMappedException('x');
        \Illuminate\Support\Facades\Log::spy();

        // report() maps first, then sees the ShouldntReport wrapper (shouldReport() alone does not map).
        $this->handler->report($e);

        expect(handlerCall($this->handler, 'mapException', $e))->toBeInstanceOf(SuppressedAttributedHttpException::class);
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('log');
    });

    it('still reports mapped exceptions that are not #[DontReport], at the mapped level', function () {
        \Illuminate\Support\Facades\Log::spy();

        $this->handler->report(new MappedPaymentException('Card declined'));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn (string $message, array $context) => $message === 'Card declined' && isset($context['error_id']));
    });

    it('leaves exceptions without attributes and Responsable exceptions untouched', function () {
        $plain       = new RuntimeException('x');
        $responsable = new ResponsableException('x');

        expect(handlerCall($this->handler, 'mapException', $plain))->toBe($plain)
            ->and(handlerCall($this->handler, 'mapException', $responsable))->toBe($responsable);
    });

    it('renders a web request with the status, the error id and the Retry-After header', function () {
        config()->set('errors.web_renderer.prefer_laravel_views', false);   // package page: it shows the message
        Route::get('/pay', fn () => throw new MappedPaymentException('Card declined'));

        $response = $this->get('/pay');

        $response->assertStatus(402)
            ->assertHeader('Retry-After', '30')
            ->assertHeader('X-Error-Id')
            ->assertSee('<h1>402</h1>', false)
            ->assertSee('Card declined');
        expect($response->headers->has('X-Laravel-Errors-Rendered'))->toBeFalse();   // internal marker is removed
    });

    it('renders a JSON request with the package payload and the same error id as the header', function () {
        Route::get('/api/pay', fn () => throw new MappedPaymentException('Card declined'));

        $response = $this->getJson('/api/pay');

        $response->assertStatus(402)
            ->assertExactJson([
                'message'  => 'Card declined',
                'errors'   => [],
                'code'     => 'HTTP_402',
                'error_id' => $response->headers->get('X-Error-Id'),
            ]);
    });
});

// ------------------------------------------------------------------------------------------------ wrapper delegation

describe('AttributedHttpException delegation to the original exception', function () {
    beforeEach(function () {
        $this->handler = wireHandler(['map_http_code' => true]);
        DelegatingException::$reportedWith = null;
    });

    it('delegates context(), report() (resolved through the container) and render()', function () {
        $mapped = handlerCall($this->handler, 'mapException', new DelegatingException('x'));

        expect($mapped->context())->toBe(['from' => 'original'])
            ->and($mapped->report())->toBeTrue()
            ->and(DelegatingException::$reportedWith)->not->toBeNull()
            ->and($mapped->render(Request::create('/'))->getContent())->toBe('rendered by the original');
    });

    it('lets Laravel use the original render() for the response', function () {
        Route::get('/delegate', fn () => throw new DelegatingException('x'));

        $this->get('/delegate')->assertStatus(418)->assertSee('rendered by the original');
    });

    it('returns false from report() when the original has no callable report()', function () {
        $plain     = handlerCall($this->handler, 'mapException', new MappedPaymentException('x'));
        $protected = handlerCall($this->handler, 'mapException', new ProtectedReportException('x'));

        expect($plain->report())->toBeFalse()
            ->and($protected->report())->toBeFalse()
            ->and($plain->context())->toBe([])
            ->and($plain->render(Request::create('/')))->toBeNull();
    });
});

// ------------------------------------------------------------------------------------------------ dont_report

describe('integrate_with_laravel.dont_report', function () {
    it('registers unmapped #[DontReport] classes with dontReport()', function () {
        $handler = wireHandler(['dont_report' => true]);

        expect($handler->shouldReport(new QuietPlainException('x')))->toBeFalse()
            ->and($handler->shouldReport(new RuntimeException('x')))->toBeTrue();
    });

    it('keeps #[Audit] classes reportable so the audit trail is written', function () {
        $handler = wireHandler(['dont_report' => true]);

        expect($handler->shouldReport(new AuditedQuietException('x')))->toBeTrue();
    });

    it('does nothing when the flag is off', function () {
        $handler = wireHandler();

        expect($handler->shouldReport(new QuietPlainException('x')))->toBeTrue();
    });
});

// ------------------------------------------------------------------------------------------------ level() and context()

describe('log level and log context', function () {
    it('registers #[LogAs] levels on unmapped classes and on the wrapper family', function () {
        $handler = wireHandler();
        $wrapper = new CriticalAttributedHttpException(500, 'x', new RuntimeException('x'));

        expect(handlerCall($handler, 'mapLogLevel', new CriticalLevelException('x')))->toBe('critical')
            ->and(handlerCall($handler, 'mapLogLevel', $wrapper))->toBe('critical')
            ->and(handlerCall($handler, 'mapLogLevel', new MappedPaymentException('x')))->toBe('warning');
    });

    it('enriches Laravel\'s own log line with the error id, code, original message and sanitized context', function () {
        $handler = wireHandler(['map_http_code' => true], ['sanitize' => ['password']]);
        $e       = new CodedException();

        $context = handlerCall($handler, 'exceptionContext', handlerCall($handler, 'mapException', $e));

        expect($context['error_code'])->toBe('INSUFFICIENT_FUNDS')
            ->and($context['original_message'])->toBe('Not enough money.')
            ->and($context['error_context'])->toBe(['accountId' => 7, 'password' => '[REDACTED]'])
            ->and($context['error_id'])->toBeString()->not->toBeEmpty();
    });
});

// ------------------------------------------------------------------------------------------------ json_decision

describe('integrate_with_laravel.json_decision', function () {
    it('makes Laravel render JSON for api_prefixes even without an Accept header', function () {
        $handler = wireHandler(['json_decision' => true]);

        expect(handlerCall($handler, 'shouldReturnJson', Request::create('/api/orders'), new RuntimeException()))->toBeTrue()
            ->and(handlerCall($handler, 'shouldReturnJson', Request::create('/orders'), new RuntimeException()))->toBeFalse();
    });

    it('leaves Laravel\'s own decision alone when the flag is off', function () {
        $handler = wireHandler();

        expect(handlerCall($handler, 'shouldReturnJson', Request::create('/api/orders'), new RuntimeException()))->toBeFalse();
    });
});

// ------------------------------------------------------------------------------------------------ native throttle

describe('native_throttle', function () {
    afterEach(fn () => $this->app->detectEnvironment(fn () => 'testing'));

    it('throttles #[RateLimit] exceptions through Laravel in production', function () {
        $this->app->detectEnvironment(fn () => 'production');
        $handler = wireHandler();

        expect($handler->shouldReport(new ThrottledException('x')))->toBeTrue()
            ->and($handler->shouldReport(new ThrottledException('x')))->toBeFalse()
            ->and($handler->shouldReport(new RuntimeException('x')))->toBeTrue();
    });

    it('is not registered outside production', function () {
        $handler = wireHandler();

        expect($handler->shouldReport(new ThrottledException('x')))->toBeTrue()
            ->and($handler->shouldReport(new ThrottledException('x')))->toBeTrue();
    });

    it('can be turned off', function () {
        $this->app->detectEnvironment(fn () => 'production');
        $handler = wireHandler(config: ['native_throttle' => false]);

        expect($handler->shouldReport(new ThrottledException('x')))->toBeTrue()
            ->and($handler->shouldReport(new ThrottledException('x')))->toBeTrue();
    });
});

// ------------------------------------------------------------------------------------------------ unified validation

describe('problem_details.unify_validation', function () {
    beforeEach(function () {
        Route::post('/api/signup', fn (Request $r) => $r->validate(['email' => 'required|email']))->middleware('web');
        Route::post('/signup', fn (Request $r) => $r->validate(['email' => 'required|email']))->middleware('web');
    });

    it('renders 422 validation errors as Problem Details for JSON requests', function () {
        wireHandler(config: ['problem_details' => ['enabled' => true, 'unify_validation' => true]]);

        $response = $this->postJson('/api/signup', ['email' => 'nope']);

        $response->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJson(['type' => 'about:blank', 'status' => 422, 'code' => 'VALIDATION_FAILED'])
            ->assertJsonStructure(['title', 'detail', 'instance', 'error_id', 'errors' => ['email']]);
    });

    it('keeps Laravel\'s redirect with the error bag for non-JSON requests', function () {
        wireHandler(config: ['problem_details' => ['enabled' => true, 'unify_validation' => true]]);

        $this->from('/form')->post('/signup', ['email' => 'nope'])
            ->assertRedirect('/form')
            ->assertSessionHasErrors('email');
    });

    it('leaves Laravel\'s default 422 payload alone when disabled', function () {
        wireHandler();

        $this->postJson('/api/signup', ['email' => 'nope'])
            ->assertStatus(422)
            ->assertJsonMissingPath('code')
            ->assertJsonStructure(['message', 'errors' => ['email']]);
    });
});

// ------------------------------------------------------------------------------------------------ code review regressions

describe('app hooks typed on the original class, with map_http_code', function () {
    it('applies the app\'s dontReport() list to the original class', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $handler->dontReport([MappedPaymentException::class]);
        \Illuminate\Support\Facades\Log::spy();

        $handler->report(new MappedPaymentException('x'));

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    });

    it('applies the app\'s dontReportWhen() callbacks to the original class', function () {
        $handler = wireHandler(['map_http_code' => true]);
        if (! method_exists($handler, 'dontReportWhen')) {
            $this->markTestSkipped('dontReportWhen() does not exist on Laravel 11.');
        }
        $handler->dontReportWhen(fn (Throwable $e) => $e instanceof MappedPaymentException);

        $mapped = handlerCall($handler, 'mapException', new MappedPaymentException('x'));

        expect(handlerCall($handler, 'shouldntReport', $mapped))->toBeTrue();
    });

    it('runs report() callbacks typed on the original class, once, with the original', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $seen    = [];
        $handler->reportable(function (MappedPaymentException $e) use (&$seen) {
            $seen[] = $e;
        });
        $e = new MappedPaymentException('x');

        $handler->report($e);

        expect($seen)->toBe([$e]);
    });

    it('stops Laravel\'s log line when such a callback returns false', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $handler->reportable(fn (MappedPaymentException $e) => false);
        \Illuminate\Support\Facades\Log::spy();

        $handler->report(new MappedPaymentException('x'));

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    });

    it('runs render() callbacks typed on the original class when the package does not render', function () {
        config()->set('app.debug', true);   // the package yields to Ignition for web requests
        $handler = wireHandler(['map_http_code' => true]);
        $handler->renderable(fn (MappedPaymentException $e, Request $r) => response('custom', 418));

        $response = $handler->render(Request::create('/pay'), new MappedPaymentException('x'));

        expect($response->getStatusCode())->toBe(418)
            ->and($response->getContent())->toBe('custom');
    });
});

describe('#[Audit] is never suppressed by Laravel-level registrations', function () {
    afterEach(fn () => $this->app->detectEnvironment(fn () => 'testing'));

    it('keeps an #[Audit] subclass of a #[DontReport] parent reportable', function () {
        $handler = wireHandler(['dont_report' => true]);

        // Both natively, per instance: dontReportWhen() on Laravel 12+, a throttle() Lottery on Laravel 11.
        expect($handler->shouldReport(new AuditedQuietChildException('x')))->toBeTrue()
            ->and($handler->shouldReport(new QuietParentException('x')))->toBeFalse();
    });

    it('does not let the native throttle drop #[Audit] + #[RateLimit] exceptions', function () {
        $this->app->detectEnvironment(fn () => 'production');
        $handler = wireHandler();

        expect($handler->shouldReport(new AuditedThrottledException('x')))->toBeTrue()
            ->and($handler->shouldReport(new AuditedThrottledException('x')))->toBeTrue()
            ->and($handler->shouldReport(new ThrottledException('x')))->toBeTrue()
            ->and($handler->shouldReport(new ThrottledException('x')))->toBeFalse();
    });
});

// ------------------------------------------------------------------------------------------------ second review regressions

describe('map_http_code keeps Laravel\'s own "never report" rules for the original', function () {
    it('does not report a mapped exception that implements ShouldntReport', function () {
        $handler = wireHandler(['map_http_code' => true]);
        \Illuminate\Support\Facades\Log::spy();

        $handler->report(new MappedShouldntReportException('x'));

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error');
    });

    it('leaves an attributed HttpException subclass to Laravel (pass-through): not wrapped, not reported', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $e       = new MappedNotFoundException('x', null, 0, ['X-Custom' => '1']);

        $mapped = handlerCall($handler, 'mapException', $e);

        expect($mapped)->toBe($e)
            ->and(handlerCall($handler, 'shouldntReport', $mapped))->toBeTrue()
            ->and($handler->render(Request::create('/x'), $e)->getStatusCode())->toBe(404);
    });
});

describe('map_http_code keeps the order of app hooks registered before ErrorHandler::handle()', function () {
    it('lets an earlier report() callback typed on the original stop the package pipeline', function () {
        $packageRan = false;
        app('events')->listen(\Isaidgitmenow\LaravelErrors\Events\ExceptionReported::class, function () use (&$packageRan) {
            $packageRan = true;
        });
        $handler = wireHandler(['map_http_code' => true], before: function (ExceptionHandler $h) {
            $h->reportable(fn (MappedPaymentException $e) => false);
        });
        \Illuminate\Support\Facades\Log::spy();

        $handler->report(new MappedPaymentException('x'));

        expect($packageRan)->toBeFalse();
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    });

    it('renders with an earlier render() callback typed on the original instead of the package', function () {
        $handler = wireHandler(['map_http_code' => true], before: function (ExceptionHandler $h) {
            $h->renderable(fn (MappedPaymentException $e, Request $r) => response('app', 418));
        });

        $response = $handler->render(Request::create('/pay'), new MappedPaymentException('x'));

        expect($response->getStatusCode())->toBe(418)
            ->and($response->getContent())->toBe('app');
    });

    it('still runs a later report() callback once, after the package pipeline', function () {
        $order   = [];
        app('events')->listen(\Isaidgitmenow\LaravelErrors\Events\ExceptionReported::class, function () use (&$order) {
            $order[] = 'package';
        });
        $handler = wireHandler(['map_http_code' => true]);
        $handler->reportable(function (MappedPaymentException $e) use (&$order) {
            $order[] = 'app';
        });

        $handler->report(new MappedPaymentException('x'));

        expect($order)->toBe(['package', 'app']);
    });
});

// ------------------------------------------------------------------------------------------------ third review regressions

describe('map_http_code and framework exceptions', function () {
    it('leaves a pass-through exception with only #[ErrorCode] to Laravel: a 422 with the field errors', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $e       = CodedValidationException::withMessages(['email' => 'The email is invalid.']);

        $response = $handler->render(Request::create('/orders', 'POST', server: ['HTTP_ACCEPT' => 'application/json']), $e);

        expect(handlerCall($handler, 'mapException', $e))->toBe($e)
            ->and($response->getStatusCode())->toBe(422)
            ->and(json_decode((string) $response->getContent(), true)['errors'] ?? null)->toBe(['email' => ['The email is invalid.']]);
    });

    it('does not apply the app\'s RuntimeException rules to a mapped exception that is not one', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $handler->dontReport([RuntimeException::class]);
        \Illuminate\Support\Facades\Log::spy();

        $handler->report(new MappedConflictException('conflict'));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once();
    });
});

// ------------------------------------------------------------------------------------------------ fourth review regressions

describe('#[DontReport] whatever path the exception takes', function () {
    it('suppresses an attributed exception that wrap() leaves unwrapped (Responsable)', function () {
        $handler = wireHandler(['map_http_code' => true, 'dont_report' => true]);
        $e       = new QuietResponsableException('x');

        expect(handlerCall($handler, 'mapException', $e))->toBe($e)
            ->and($handler->shouldReport($e))->toBeFalse();
    });

    it('on Laravel 11, is not bypassed by a throttle() the app registered first', function () {
        if (method_exists(app(ExceptionHandler::class), 'dontReportWhen')) {
            $this->markTestSkipped('Laravel 12+ suppresses through dontReportWhen().');
        }

        $handler = wireHandler(['dont_report' => true], before: function (ExceptionHandler $h) {
            $h->throttleUsing(fn (Throwable $e) => \Illuminate\Cache\RateLimiting\Limit::perMinute(300));
        });

        expect($handler->shouldReport(new QuietParentException('x')))->toBeFalse()
            ->and($handler->shouldReport(new AuditedQuietChildException('x')))->toBeTrue();
    });
});

describe('map_http_code and the app\'s own registrations', function () {
    it('keeps a map() the app registered for an attributed class', function () {
        $handler = wireHandler(['map_http_code' => true], before: function (ExceptionHandler $h) {
            $h->map(MappedPaymentException::class, fn (MappedPaymentException $e) => new LogicException('app mapping'));
        });

        expect(handlerCall($handler, 'mapException', new MappedPaymentException('x'))->getMessage())->toBe('app mapping');
    });

    it('logs the thrown message, not the attributed cause\'s, for a non-transparent chain', function () {
        $handler = wireHandler(['map_http_code' => true]);
        $e       = new LogicException('state corrupted', 0, new CodedException());

        $context = handlerCall($handler, 'exceptionContext', handlerCall($handler, 'mapException', $e));

        expect($context['original_message'])->toBe('state corrupted');
    });
});
