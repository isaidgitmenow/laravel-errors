<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\View\FileViewFinder;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Audit\AuditRecord;
use Isaidgitmenow\LaravelErrors\Audit\DatabaseAuditSink;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\Detectors\ApiDetector;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Renderers\WebRenderer;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributeReader;
use Isaidgitmenow\LaravelErrors\Support\AttributeScanner;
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

    it('still skips unattributed wrappers to reach the attributed cause', function () {
        $cause = new CrCardDeclined('declined');
        $e     = new RuntimeException('wrapper', previous: $cause);

        expect(ExceptionInspector::origin($e))->toBe($cause)
            ->and(ExceptionInspector::httpCode($e))->toBe(402);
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
        DB::shouldReceive('table')->with('cr_audit')->andReturn($builder);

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
