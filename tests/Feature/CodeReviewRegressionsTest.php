<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\View\FileViewFinder;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Audit\AuditRecord;
use Isaidgitmenow\LaravelErrors\Audit\DatabaseAuditSink;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\Detectors\ApiDetector;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Renderers\InertiaRenderer;
use Isaidgitmenow\LaravelErrors\Renderers\WebRenderer;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributeReader;
use Isaidgitmenow\LaravelErrors\Support\AttributeScanner;
use Isaidgitmenow\LaravelErrors\Support\AttributedExceptionMapper;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\DataSanitizer;
use Isaidgitmenow\LaravelErrors\Support\Masker;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedPaymentException;
use Symfony\Component\HttpFoundation\Response;

// ---------------------------------------------------------------- fixtures

final class CrCustomApiRenderer implements ExceptionRendererInterface
{
    public function render(Throwable $e, Request $request): ?Response
    {
        return response('custom-api', 499);
    }
}

final class CrRecordingReporter implements ErrorReporterInterface
{
    /** @var list<Throwable> */
    public static array $seen = [];

    public function shouldReport(Throwable $e): bool { return true; }

    public function report(Throwable $e): bool
    {
        self::$seen[] = $e;

        return true;
    }
}

class CrContextFailsException extends RuntimeException
{
    public int $orderId = 7;

    /** @return array<string, mixed> */
    #[WithContext]
    public function customer(): array
    {
        throw new LogicException('customer is null');
    }

    /** @return array<string, mixed> */
    #[WithContext]
    public function order(): array
    {
        return ['order' => $this->orderId];
    }
}

#[HttpCode(402)]
#[DontReport]
#[ErrorCode('CARD_DECLINED')]
class CrCardDeclined extends RuntimeException {}

#[HttpCode(409)]
#[ErrorCode('ORDER_FAILED')]
class CrOrderFailed extends RuntimeException {}

// ---------------------------------------------------------------- addContext()

describe('addContext()', function () {
    it('overrides the renderer of a detector already listed in errors.contexts', function () {
        $response = app(ErrorManagerInterface::class)
            ->addContext(ApiDetector::class, CrCustomApiRenderer::class)
            ->render(new RuntimeException('x'), Request::create('/api/orders'));

        expect($response?->getStatusCode())->toBe(499)
            ->and($response?->getContent())->toBe('custom-api');
    });
});

// ---------------------------------------------------------------- #[WithContext] that throws

describe('a #[WithContext] method that throws', function () {
    beforeEach(function () {
        CrRecordingReporter::$seen = [];
        ExceptionInspector::flushCache();
    });

    it('keeps the rest of the context and marks the failing method', function () {
        expect(ExceptionInspector::context(new CrContextFailsException()))
            ->toBe(['__context_failed' => ['customer'], 'order' => 7]);
    });

    it('does not stop the reporters', function () {
        $e = new CrContextFailsException();

        app(ErrorManagerInterface::class)->addReporter(CrRecordingReporter::class)->report($e);

        expect(CrRecordingReporter::$seen)->toBe([$e]);
    });
});

// ---------------------------------------------------------------- origin()

describe('origin() with several attributed exceptions in the chain', function () {
    beforeEach(fn () => ExceptionInspector::flushCache());

    it('uses the thrown exception\'s attributes, not its cause\'s', function () {
        $e = new CrOrderFailed('order failed', previous: new CrCardDeclined('declined'));

        expect(ExceptionInspector::origin($e))->toBe($e)
            ->and(ExceptionInspector::httpCode($e))->toBe(409)
            ->and(ExceptionInspector::errorCode($e))->toBe('ORDER_FAILED')
            ->and(ExceptionInspector::shouldNotReport($e))->toBeFalse();
    });

    it('still skips framework wrappers (ViewException) to reach the attributed cause', function () {
        $cause = new CrCardDeclined('declined');
        $e     = new Illuminate\View\ViewException('wrapper', 0, 1, __FILE__, __LINE__, $cause);

        expect(ExceptionInspector::origin($e))->toBe($cause)
            ->and(ExceptionInspector::httpCode($e))->toBe(402)
            ->and(ExceptionInspector::shouldNotReport($e))->toBeTrue();
    });

    it('does not let a #[DontReport] cause silence an unrelated exception that wraps it', function () {
        $e = new LogicException('ledger out of sync', 0, new CrCardDeclined('declined'));

        expect(ExceptionInspector::shouldNotReport($e))->toBeFalse()
            ->and(ExceptionInspector::httpCode($e))->toBe(500)
            ->and(ExceptionInspector::errorCode($e))->toBeNull()
            ->and(app(ErrorManagerInterface::class)->report($e))->toBeTrue();
    });
});

// ---------------------------------------------------------------- production cache, console

describe('AttributeCache in production, ordinary artisan commands', function () {
    beforeEach(function () {
        $this->originalArgv = $_SERVER['argv'] ?? [];
        File::delete($this->app->bootstrapPath('cache/errors.php'));
        $this->app->detectEnvironment(fn () => 'production');
    });

    afterEach(function () {
        $_SERVER['argv'] = $this->originalArgv;
        $this->app->detectEnvironment(fn () => 'testing');
    });

    it('scans instead of failing for commands like migrate or tinker', function (string $command) {
        $_SERVER['argv'] = ['artisan', $command];

        $cache = new AttributeCache(
            app:     $this->app,
            reader:  new AttributeReader(),
            scanner: new AttributeScanner(new AttributeReader()),
            store:   Cache::store(),
            config:  [
                'integrate_with_laravel' => ['map_http_code' => true],
                'scan_paths'             => [dirname(__DIR__) . '/Fixtures/Exceptions'],
            ],
        );

        expect($cache->all())->toHaveKey(MappedPaymentException::class);
    })->with(['migrate', 'tinker', 'storage:link']);
});

// ---------------------------------------------------------------- UTF-8

describe('UTF-8 safety', function () {
    it('masks by character, not by byte', function () {
        expect(Masker::mask('ștefan@x.ro', 'email'))->toBe('ș***@x.ro')
            ->and(Masker::mask('Ștefănescu', 'first_last'))->toBe('Ș***u')
            ->and(Masker::mask('cod-ăîșț', 'last4'))->toBe('****ăîșț')
            ->and(Masker::mask('ăîș', 'length'))->toBe('[REDACTED:3]');
    });

    it('produces valid UTF-8 from the sanitizer for invalid and long multibyte strings', function () {
        $out = DataSanitizer::sanitize([
            'broken' => "ab\xC3",
            'long'   => str_repeat('ș', 5000),   // 10 000 bytes: truncated at 8192 bytes
        ]);

        expect(mb_check_encoding($out['broken'], 'UTF-8'))->toBeTrue()
            ->and(mb_check_encoding($out['long'], 'UTF-8'))->toBeTrue()
            ->and($out['long'])->toEndWith('…[truncated]');
    });

    it('writes the audit row even when the context contains invalid UTF-8', function () {
        $inserted = null;
        $builder  = Mockery::mock();
        $builder->shouldReceive('insert')->once()->andReturnUsing(function (array $data) use (&$inserted) {
            $inserted = $data;

            return true;
        });
        DB::shouldReceive('connection')->with(null)->andReturn(Mockery::mock(['table' => $builder]));

        (new DatabaseAuditSink('cr_audit'))->write(new AuditRecord(
            errorId: 'id', exceptionClass: 'X', message: 'm', httpStatus: 500, errorCode: null,
            logLevel: 'error', category: 'general', retention: '7 years',
            retainUntil: new DateTimeImmutable('+7 years'), context: ['name' => "\xC8"],
        ));

        expect($inserted['context'] ?? null)->toBeString()
            ->and(json_decode((string) $inserted['context'], true, flags: JSON_THROW_ON_ERROR))->toBe(['name' => "\u{FFFD}"]);
    });
});

// ---------------------------------------------------------------- WebRenderer + Laravel views

describe('web_renderer.prefer_laravel_views on the first error of a process', function () {
    it('uses Laravel\'s errors::{status} even before Laravel registered the namespace', function () {
        $finder = view()->getFinder();
        expect($finder)->toBeInstanceOf(FileViewFinder::class);
        (fn () => $this->hints = array_diff_key($this->hints, ['errors' => true]))->call($finder);

        $content = (string) (new WebRenderer())->render(new RuntimeException('x'), Request::create('/'))?->getContent();

        expect($content)->toContain('Server Error')
            ->and($content)->not->toContain('<h1>500</h1>');   // the package view's markup
    });
});

// ---------------------------------------------------------------- second review regressions

#[HttpCode(403)]
class CrNotOwner extends RuntimeException {}

#[HttpCode(409)]
#[TranslatedMessage('cr.order_failed', params: ['ref' => 'orderRef'])]
class CrTranslatedParamFails extends RuntimeException
{
    public function orderRef(): string
    {
        throw new LogicException('order is null');
    }
}

describe('WebRenderer with Laravel\'s error views', function () {
    it('renders errors::403, which needs $exception, with the public message', function () {
        $response = (new WebRenderer())->render(new CrNotOwner('You do not own this order.'), Request::create('/'));

        expect($response?->getStatusCode())->toBe(403)
            ->and((string) $response?->getContent())->toContain('You do not own this order.');
    });
});

describe('InertiaRenderer flash loop guard', function () {
    $sameUrl = fn (string $target, string $current): bool => (new ReflectionMethod(InertiaRenderer::class, 'sameUrl'))
        ->invoke(null, $target, Request::create($current));

    it('treats a reordered query string as the same page', function () use ($sameUrl) {
        expect($sameUrl('http://localhost/items?sort=name&page=2', 'http://localhost/items?page=2&sort=name'))->toBeTrue();
    });

    it('ignores scheme and host (proxies) and a trailing slash', function () use ($sameUrl) {
        expect($sameUrl('https://shop.test/items/', 'http://10.0.0.5/items'))->toBeTrue();
    });

    it('still redirects to a different page or query', function () use ($sameUrl) {
        expect($sameUrl('http://localhost/cart', 'http://localhost/items'))->toBeFalse()
            ->and($sameUrl('http://localhost/items?page=1', 'http://localhost/items?page=2'))->toBeFalse();
    });
});

describe('a #[TranslatedMessage] parameter method that throws', function () {
    beforeEach(fn () => ExceptionInspector::flushCache());

    it('does not break mapping: the exception is still wrapped with its status', function () {
        $e = new CrTranslatedParamFails('x');

        $mapped = app(AttributedExceptionMapper::class)->wrap($e);

        expect($mapped)->toBeInstanceOf(AttributedHttpException::class)
            ->and($mapped->getStatusCode())->toBe(409);
    });
});

describe('CriticalLog when the cache store is down', function () {
    it('still logs, once per window, using an in-process dedupe', function () {
        Cache::shouldReceive('add')->andThrow(new RuntimeException('redis down'));
        Log::spy();

        $failure = new RuntimeException('sink failed ' . uniqid());
        CriticalLog::once('cr test', $failure);
        CriticalLog::once('cr test', $failure);

        Log::shouldHaveReceived('critical')->once();
    });
});

describe('non-finite floats in the context', function () {
    it('are turned into strings by the sanitizer', function () {
        expect(DataSanitizer::sanitize(['ratio' => INF, 'neg' => -INF, 'nan' => NAN]))
            ->toBe(['ratio' => 'INF', 'neg' => '-INF', 'nan' => 'NAN']);
    });

    it('never lose the audit row in the database sink', function () {
        $inserted = null;
        $builder  = Mockery::mock();
        $builder->shouldReceive('insert')->once()->andReturnUsing(function (array $data) use (&$inserted) {
            $inserted = $data;

            return true;
        });
        DB::shouldReceive('connection')->with(null)->andReturn(Mockery::mock(['table' => $builder]));

        (new DatabaseAuditSink('cr_audit'))->write(new AuditRecord(
            errorId: 'id', exceptionClass: 'X', message: 'm', httpStatus: 500, errorCode: null,
            logLevel: 'error', category: 'general', retention: '7 years',
            retainUntil: new DateTimeImmutable('+7 years'), context: ['ratio' => INF, 'ok' => 1],
        ));

        expect(json_decode((string) ($inserted['context'] ?? ''), true))->toBe(['ratio' => 0, 'ok' => 1]);
    });
});

// ---------------------------------------------------------------- third review regressions

#[HttpCode(409)]
class CrConflict extends RuntimeException {}

final class CrBrokenStringable implements Stringable
{
    public function __toString(): string
    {
        throw new LogicException('relation not loaded');
    }
}

describe('WebRenderer generic 4xx / 5xx pages', function () {
    beforeEach(function () {
        $this->viewDir = sys_get_temp_dir() . '/laravel-errors-xx-' . uniqid();
        File::ensureDirectoryExists($this->viewDir);
        file_put_contents("{$this->viewDir}/4xx.blade.php", 'app-4xx');
        view()->replaceNamespace('errors', [$this->viewDir]);
    });

    afterEach(fn () => File::deleteDirectory($this->viewDir));

    it('uses the app\'s errors::4xx page when there is no page for the exact status', function () {
        $response = (new WebRenderer())->render(new CrConflict('x'), Request::create('/'));

        expect($response?->getStatusCode())->toBe(409)
            ->and($response?->getContent())->toBe('app-4xx');
    });

    it('still prefers the package page when prefer_laravel_views is false', function () {
        $response = (new WebRenderer(['web_renderer' => ['prefer_laravel_views' => false]]))->render(new CrConflict('x'), Request::create('/'));

        expect((string) $response?->getContent())->toContain('<h1>409</h1>');
    });
});

describe('queue workers', function () {
    it('keeps the error id until the worker has reported the failed job, and resets it for the next job', function () {
        $e   = new RuntimeException('job failed');
        $job = Mockery::mock(Illuminate\Contracts\Queue\Job::class)->shouldIgnoreMissing();
        $job->shouldReceive('payload')->andReturn([]);
        $id  = Isaidgitmenow\LaravelErrors\Support\ErrorIdentity::for($e);

        event(new Illuminate\Queue\Events\JobExceptionOccurred('sync', $job, $e));
        expect(Isaidgitmenow\LaravelErrors\Support\ErrorIdentity::for($e))->toBe($id);

        event(new Illuminate\Queue\Events\JobProcessing('sync', $job));
        expect(Isaidgitmenow\LaravelErrors\Support\ErrorIdentity::for($e))->not->toBe($id);
    });
});

describe('DatabaseAuditSink column limits', function () {
    it('scrubs and truncates the message and the request id instead of losing the row', function () {
        $inserted = null;
        $builder  = Mockery::mock();
        $builder->shouldReceive('insert')->once()->andReturnUsing(function (array $data) use (&$inserted) {
            $inserted = $data;

            return true;
        });
        DB::shouldReceive('connection')->with(null)->andReturn(Mockery::mock(['table' => $builder]));

        (new DatabaseAuditSink('cr_audit'))->write(new AuditRecord(
            errorId: 'id', exceptionClass: 'X', message: "bad \xC8 byte", httpStatus: 500, errorCode: null,
            logLevel: 'error', category: 'general', retention: '7 years',
            retainUntil: new DateTimeImmutable('+7 years'), context: [], requestId: str_repeat('ș', 300),
        ));

        expect(mb_check_encoding($inserted['message'], 'UTF-8'))->toBeTrue()
            ->and(strlen($inserted['request_id']))->toBeLessThanOrEqual(255)
            ->and(mb_check_encoding($inserted['request_id'], 'UTF-8'))->toBeTrue();
    });
});

describe('Masker with a Stringable whose __toString() throws', function () {
    it('redacts that value instead of failing', function () {
        expect(Masker::mask(new CrBrokenStringable(), 'last4'))->toBe(Masker::REDACTED);
    });
});

describe('#[Audit] retention', function () {
    it('rejects an interval it cannot parse', function () {
        expect(fn () => new Isaidgitmenow\LaravelErrors\Attributes\Audit(retention: '7 yeras'))
            ->toThrow(InvalidArgumentException::class, '7 yeras');
    });

    it('accepts the documented formats', function (string $retention) {
        expect((new Isaidgitmenow\LaravelErrors\Attributes\Audit(retention: $retention))->retention)->toBe($retention);
    })->with(['7 years', '90 days', '30d', 'P7Y']);
});

// ---------------------------------------------------------------- fourth review regressions

final class CrMethodBlocked extends Exception implements Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 405;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return ['Allow' => 'GET'];
    }
}

describe('exception headers on responses built by the package', function () {
    it('keeps the headers of an HttpExceptionInterface exception', function () {
        $request  = Request::create('/api/orders', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = app(ErrorManagerInterface::class)->render(new CrMethodBlocked('blocked'), $request);

        expect($response?->getStatusCode())->toBe(405)
            ->and($response?->headers->get('Allow'))->toBe('GET');
    });
});

describe('synchronous jobs', function () {
    it('keep the error id of the request they run in', function () {
        $e   = new RuntimeException('request failed');
        $id  = Isaidgitmenow\LaravelErrors\Support\ErrorIdentity::for($e);
        $job = new Illuminate\Queue\Jobs\SyncJob(app(), '{}', 'sync', 'default');

        event(new Illuminate\Queue\Events\JobProcessing('sync', $job));
        event(new Illuminate\Queue\Events\JobProcessed('sync', $job));

        expect(Isaidgitmenow\LaravelErrors\Support\ErrorIdentity::for($e))->toBe($id);
    });
});
