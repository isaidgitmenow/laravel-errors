<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\View\ViewException;
use Isaidgitmenow\LaravelErrors\Attributes\LogAs;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\ErrorHandler;
use Isaidgitmenow\LaravelErrors\Events\ExceptionReported;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributedExceptionMapper;
use Isaidgitmenow\LaravelErrors\Support\AttributeValidator;
use Isaidgitmenow\LaravelErrors\Support\DataSanitizer;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CodedValidationException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CriticalLevelException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedCardDeclinedException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedPaymentException;

#[LogAs('info')]
class FrInfoParentException extends RuntimeException {}

#[LogAs('critical')]
class FrCriticalChildException extends FrInfoParentException {}

/**
 * @param array<string, bool>  $flags
 * @param list<string>|null    $scanPaths  null = fixture exceptions; [] = empty cache (production without errors:cache)
 * @param (Closure(ExceptionHandler): void)|null $before
 */
function frWireHandler(array $flags = [], ?array $scanPaths = null, ?Closure $before = null): ExceptionHandler
{
    config()->set('errors.scan_paths', $scanPaths ?? [dirname(__DIR__) . '/Fixtures/Exceptions']);
    config()->set('errors.integrate_with_laravel', $flags + ['map_http_code' => false, 'dont_report' => false, 'json_decision' => false]);

    app()->forgetInstance(AttributeCache::class);
    app(AttributedExceptionMapper::class)->flush();
    ExceptionInspector::flushCache();

    $handler = app(ExceptionHandler::class);
    if ($before !== null) {
        $before($handler);
    }
    ErrorHandler::handle(new Exceptions($handler));

    return $handler;
}

function frCall(ExceptionHandler $handler, string $method, mixed ...$args): mixed
{
    return (fn () => $this->{$method}(...$args))->call($handler);
}

function frViewException(Throwable $previous): ViewException
{
    return new ViewException('view failed', 0, 1, __FILE__, __LINE__, $previous);
}

// ------------------------------------------------------------------------------------------ subject()

describe('a plain chained exception (no attributes anywhere)', function () {
    beforeEach(function () {
        $this->sql = new PDOException('SQLSTATE[23000]: Integrity constraint violation (SQL: insert into orders ...)');
        $this->e   = new RuntimeException('Checkout failed', 0, $this->sql);
    });

    it('is described by the thrown exception, not by its root cause', function () {
        expect(ExceptionInspector::subject($this->e))->toBe($this->e)
            ->and(ExceptionInspector::origin($this->e))->toBe($this->sql);   // origin() still reaches the cause (context)
    });

    it('logs the thrown message as original_message', function () {
        $handler = frWireHandler();

        expect(frCall($handler, 'exceptionContext', $this->e)['original_message'])->toBe('Checkout failed');
    });

    it('never sends the SQL of the cause to the client with expose_messages = always', function () {
        expect(MessageResolver::public($this->e, 500, ['expose_messages' => 'always']))->toBe('Checkout failed');
    });

    it('passes the thrown exception to ExceptionReported listeners', function () {
        Event::fake([ExceptionReported::class]);

        app(ErrorManagerInterface::class)->report($this->e);

        Event::assertDispatched(ExceptionReported::class, fn (ExceptionReported $event) => $event->exception === $this->e);
    });

    it('still looks through framework wrappers (ViewException) to the first real exception', function () {
        expect(ExceptionInspector::subject(frViewException($this->e)))->toBe($this->e);
    });

    it('keeps the attributed cause behind a framework wrapper as the subject', function () {
        $cause = new MappedPaymentException('Card declined');

        expect(ExceptionInspector::subject(frViewException($cause)))->toBe($cause)
            ->and(ExceptionInspector::httpCode(frViewException($cause)))->toBe(402);
    });
});

// ------------------------------------------------------------------------------------------ lazy log levels

describe('log levels when the attribute cache is empty (production without errors:cache)', function () {
    beforeEach(function () {
        $this->handler = frWireHandler(scanPaths: []);
        Log::spy();
    });

    it('logs an attributed exception at its #[LogAs] level', function () {
        $this->handler->report(new CriticalLevelException('boom'));

        Log::shouldHaveReceived('critical')->once();
    });

    it('lets a subclass keep its own level after its parent was registered', function () {
        $this->handler->report(new FrInfoParentException('parent'));
        $this->handler->report(new FrCriticalChildException('child'));

        Log::shouldHaveReceived('info')->once();
        Log::shouldHaveReceived('critical')->once();
    });

    it('does not override a level() the app registered for the class', function () {
        $handler = frWireHandler(scanPaths: [], before: fn (ExceptionHandler $h) => $h->level(CriticalLevelException::class, 'debug'));

        $handler->report(new CriticalLevelException('boom'));

        Log::shouldHaveReceived('debug')->once();
        Log::shouldNotHaveReceived('critical');
    });
});

// ------------------------------------------------------------------------------------------ app map() on a parent class

describe('an app map() registered for a parent class of an attributed exception', function () {
    it('wins when registered before ErrorHandler::handle()', function () {
        $handler = frWireHandler(['map_http_code' => true], before: fn (ExceptionHandler $h) => $h->map(
            RuntimeException::class,
            fn (RuntimeException $e) => new LogicException('mapped by the app'),
        ));

        $mapped = frCall($handler, 'mapException', new MappedCardDeclinedException('x'));

        expect($mapped)->toBeInstanceOf(LogicException::class)
            ->and($mapped->getMessage())->toBe('mapped by the app');
    });

    it('wins when registered after ErrorHandler::handle()', function () {
        $handler = frWireHandler(['map_http_code' => true]);
        $handler->map(RuntimeException::class, fn (RuntimeException $e) => new LogicException('mapped by the app'));

        $mapped = frCall($handler, 'mapException', new MappedCardDeclinedException('x'));

        expect($mapped)->toBeInstanceOf(LogicException::class)
            ->and($mapped->getMessage())->toBe('mapped by the app');
    });

    it('does not change the package mapping when the app maps an unrelated class', function () {
        $handler = frWireHandler(['map_http_code' => true]);
        $handler->map(InvalidArgumentException::class, fn (InvalidArgumentException $e) => new LogicException('unrelated'));

        expect(frCall($handler, 'mapException', new MappedCardDeclinedException('x')))->toBeInstanceOf(AttributedHttpException::class);
    });
});

// ------------------------------------------------------------------------------------------ pass-through in chains

describe('isPassThrough() through exception chains', function () {
    beforeEach(fn () => $this->manager = app(ErrorManagerInterface::class));

    it('passes a pass_through cause through a ViewException', function () {
        expect($this->manager->isPassThrough(frViewException(new ModelNotFoundException())))->toBeTrue();
    });

    it('does not pass a pass_through cause through a non-transparent exception inside a view', function () {
        $e = frViewException(new LogicException('render failed', 0, new ModelNotFoundException()));

        expect($this->manager->isPassThrough($e))->toBeFalse();
    });

    it('treats an attributed pass_through subclass the same inside a view as when thrown directly', function () {
        $e = CodedValidationException::withMessages(['field' => 'invalid']);

        expect($this->manager->isPassThrough($e))->toBeTrue()
            ->and($this->manager->isPassThrough(frViewException($e)))->toBeTrue();
    });

    it('stops at an attributed exception that is not pass_through', function () {
        $e = frViewException(new MappedPaymentException('x', 0, new ModelNotFoundException()));

        expect($this->manager->isPassThrough($e))->toBeFalse();
    });
});

// ------------------------------------------------------------------------------------------ error id in JSON

describe('the error id in JSON responses', function () {
    beforeEach(fn () => $this->slots = app(HandlerSlots::class));

    it('leaves a top-level JSON list untouched (header only)', function () {
        $response = $this->slots->runRespond(new JsonResponse([['field' => 'x']], 409), new RuntimeException('x'), Request::create('/'));

        expect($response->getData(true))->toBe([['field' => 'x']])
            ->and($response->headers->has('X-Error-Id'))->toBeTrue();
    });

    it('adds it to a JSON object, including an empty one', function () {
        $object = $this->slots->runRespond(new JsonResponse(['message' => 'x'], 409), new RuntimeException('x'), Request::create('/'));
        $empty  = $this->slots->runRespond(new JsonResponse(new stdClass(), 409), new RuntimeException('y'), Request::create('/'));

        expect($object->getData(true))->toHaveKeys(['message', 'error_id'])
            ->and($empty->getData(true))->toHaveKey('error_id');
    });
});

// ------------------------------------------------------------------------------------------ errors:doctor

describe('the errors:doctor warning for pass_through classes', function () {
    $data = ['dont_report' => true, 'rate_limit' => ['max' => 5, 'interval' => 60, 'by' => 'class']];

    it('reports #[DontReport] as ignored with the default flags, and #[RateLimit] only outside production', function () use ($data) {
        $issues = (new AttributeValidator())->validate([CodedValidationException::class => $data]);

        expect($issues)->toHaveCount(1)
            ->and($issues[0]['message'])->toContain('#[DontReport]')
            ->and($issues[0]['message'])->toContain('#[RateLimit] (outside production)');
    });

    it('does not report #[DontReport] when integrate_with_laravel.dont_report applies it natively', function () use ($data) {
        config()->set('errors.integrate_with_laravel.dont_report', true);

        $issues = (new AttributeValidator())->validate([CodedValidationException::class => $data]);

        expect($issues[0]['message'])->not->toContain('#[DontReport]');
    });

    it('reports #[RateLimit] as ignored everywhere when native_throttle is off', function () use ($data) {
        config()->set('errors.native_throttle', false);

        $issues = (new AttributeValidator())->validate([CodedValidationException::class => ['rate_limit' => $data['rate_limit']]]);

        expect($issues[0]['message'])->toContain('#[RateLimit] is ignored');
    });
});

// ------------------------------------------------------------------------------------------ sanitizer budget

describe('DataSanitizer node budget', function () {
    it('keeps exactly MAX_NODES values without a truncation marker', function () {
        $out = DataSanitizer::sanitize(range(1, 2000));

        expect($out)->toHaveCount(2000)->not->toHaveKey('__truncated');
    });

    it('marks the data as truncated from node MAX_NODES + 1', function () {
        $out = DataSanitizer::sanitize(range(1, 2001));

        expect($out)->toHaveCount(2001)
            ->and($out['__truncated'])->toBe('[max-nodes-2000]')
            ->and($out[1999])->toBe(2000);
    });
});
