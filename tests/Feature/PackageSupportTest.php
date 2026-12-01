<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Isaidgitmenow\LaravelErrors\Attributes\Audit;
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\LogAs;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\RetryAfter;
use Isaidgitmenow\LaravelErrors\Attributes\Sensitive;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Renderers\ApiRenderer;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributeReader;
use Isaidgitmenow\LaravelErrors\Support\AttributeScanner;
use Isaidgitmenow\LaravelErrors\Support\AttributeValidator;
use Isaidgitmenow\LaravelErrors\Support\CallableResolver;
use Isaidgitmenow\LaravelErrors\Support\RateLimitKey;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CodedException;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedPaymentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

// ---------------------------------------------------------------- fixtures

#[TranslatedMessage('support.items_left', params: ['name', 'ref' => 'reference'], choice: 'count')]
class ItemsLeftException extends RuntimeException
{
    public function __construct(
        public string $name = 'Ana',
        public int $count = 3,
        #[Sensitive('last4')] public string $secret = 'should-not-leak',
    ) {
        parent::__construct('internal');
    }

    public function reference(): string
    {
        return 'REF-1';
    }
}

#[TranslatedMessage('support.masked', params: ['secret'])]
class MaskedParamException extends RuntimeException
{
    public function __construct(#[Sensitive('last4')] public string $secret = 'tok_123456789')
    {
        parent::__construct('internal');
    }
}

#[TranslatedMessage('support.missing_key')]
class UntranslatedException extends RuntimeException {}

/** Invalid attribute on a class that is NOT in scan_paths (e.g. a vendor class). */
#[HttpCode(200)]
class InvalidVendorException extends RuntimeException {}

final class InvokableFormatter
{
    /** @return array<string, mixed> */
    public function __invoke(\Throwable $e, Request $request): array
    {
        return ['formatted' => true, 'path' => $request->path()];
    }
}

final class NotInvokable {}

function fixturesPath(): string
{
    return dirname(__DIR__) . '/Fixtures/Exceptions';
}

#[\Isaidgitmenow\LaravelErrors\Attributes\ReportTo(['payments', 'nowhere'])]
#[LogAs('critical')]
class RoutedPaymentException extends RuntimeException {}

// ---------------------------------------------------------------- LogReporter routing

describe('LogReporter #[ReportTo] routing', function () {
    beforeEach(function () {
        ExceptionInspector::flushCache();
        config()->set('logging.channels.payments', ['driver' => 'single', 'path' => storage_path('logs/payments.log')]);
    });

    it('logs to each configured channel at the exception level, with the error id and context', function () {
        $payments = \Mockery::spy(\Psr\Log\LoggerInterface::class);
        Log::spy();
        Log::shouldReceive('channel')->with('payments')->andReturn($payments);

        (new \Isaidgitmenow\LaravelErrors\Reporters\LogReporter())->report(new RoutedPaymentException('Charge failed'));

        $payments->shouldHaveReceived('log')->once()->withArgs(
            fn (string $level, string $message, array $context) => $level === 'critical'
                && $message === 'Charge failed'
                && isset($context['error_id'], $context['exception'])
        );
    });

    it('flags an unknown channel once on the critical log instead of writing a second default-channel line', function () {
        Log::spy();
        Log::shouldReceive('channel')->andReturn(\Mockery::spy(\Psr\Log\LoggerInterface::class));

        $reporter = new \Isaidgitmenow\LaravelErrors\Reporters\LogReporter();
        $reporter->report(new RoutedPaymentException('one'));
        $reporter->report(new RoutedPaymentException('two'));

        Log::shouldHaveReceived('critical')->once()
            ->withArgs(fn (string $message) => str_contains($message, 'Unknown log channel [nowhere]'));
        Log::shouldNotHaveReceived('log');
    });

    it('skips routing when the environments restriction does not match', function () {
        expect((new \Isaidgitmenow\LaravelErrors\Reporters\LogReporter())->shouldReport(new \Tests\Feature\Support\ProdOnlyException()))->toBeFalse();
    });
});

#[\Isaidgitmenow\LaravelErrors\Attributes\ReportTo('payments', environments: ['production'])]
class ProdOnlyException extends RuntimeException {}

// ---------------------------------------------------------------- errors:list / errors:clear

describe('errors:list', function () {
    beforeEach(function () {
        config()->set('errors.scan_paths', [fixturesPath()]);
        $this->app->forgetInstance(AttributeCache::class);
    });

    it('renders a table of the attributed classes', function () {
        $this->artisan('errors:list')
            ->expectsOutputToContain('MappedPaymentException')
            ->expectsOutputToContain('INSUFFICIENT_FUNDS')
            ->assertSuccessful();
    });

    it('filters by attribute key', function () {
        $this->artisan('errors:list', ['--attribute' => 'error_code'])
            ->expectsOutputToContain('CodedException')
            ->doesntExpectOutputToContain('MappedPaymentException')
            ->assertSuccessful();
    });

    it('outputs the raw metadata as JSON', function () {
        $this->artisan('errors:list', ['--json' => true])
            ->expectsOutputToContain('"http_code": 402')
            ->assertSuccessful();
    });

    it('says so when there is nothing to list', function () {
        config()->set('errors.scan_paths', []);
        $this->app->forgetInstance(AttributeCache::class);

        $this->artisan('errors:list')
            ->expectsOutputToContain('No attributed exception classes found.')
            ->assertSuccessful();
    });
});

describe('errors:clear', function () {
    beforeEach(function () {
        $this->cacheFile = $this->app->bootstrapPath('cache/errors.php');
        File::ensureDirectoryExists(dirname($this->cacheFile));
    });

    afterEach(fn () => File::delete($this->cacheFile));

    it('deletes the cache file', function () {
        file_put_contents($this->cacheFile, '<?php return [];');

        $this->artisan('errors:clear')->expectsOutputToContain('Errors cache cleared.')->assertSuccessful();

        expect(file_exists($this->cacheFile))->toBeFalse();
    });

    it('succeeds when there is no cache file', function () {
        File::delete($this->cacheFile);

        $this->artisan('errors:clear')->expectsOutputToContain('No errors cache file found.')->assertSuccessful();
    });

    it('round-trips with errors:cache, and the written cache is what AttributeCache loads', function () {
        config()->set('errors.scan_paths', [fixturesPath()]);

        $this->artisan('errors:cache')->assertSuccessful();
        $cached = require $this->cacheFile;
        $this->app->forgetInstance(AttributeCache::class);

        expect($cached['version'])->toBe(AttributeCache::VERSION)
            ->and($cached['classes'])->toHaveKey(MappedPaymentException::class)
            ->and(app(AttributeCache::class)->for(MappedPaymentException::class))->toBe($cached['classes'][MappedPaymentException::class]);
    });
});

// ---------------------------------------------------------------- attribute constructors

describe('attribute validation at construction', function () {
    it('rejects invalid arguments', function (\Closure $make) {
        expect($make)->toThrow(\InvalidArgumentException::class);
    })->with([
        'RetryAfter(0)'              => fn () => new RetryAfter(0),
        'Sensitive(unknown mask)'    => fn () => new Sensitive('bogus'),
        'RateLimit(max 0)'           => fn () => new RateLimit(0),
        'RateLimit(interval 0)'      => fn () => new RateLimit(1, 0),
        'RateLimit(unknown by)'      => fn () => new RateLimit(1, 1, 'bogus'),
        'Audit(bad category)'        => fn () => new Audit(category: 'Bad Category'),
        'ErrorCode(lowercase)'       => fn () => new ErrorCode('lower_case'),
        'ErrorCode(too short)'       => fn () => new ErrorCode('AB'),
        'LogAs(unknown level)'       => fn () => new LogAs('loud'),
    ]);

    it('accepts every documented #[Sensitive] mask and #[RateLimit] strategy', function () {
        foreach (Sensitive::MASKS as $mask) {
            expect((new Sensitive($mask))->mask)->toBe($mask);
        }
        foreach (RateLimit::BY as $by) {
            expect((new RateLimit(1, 1, $by))->by)->toBe($by);
        }
        expect((new Sensitive())->mask)->toBe('full')
            ->and((new RetryAfter(1))->seconds)->toBe(1);
    });
});

// ---------------------------------------------------------------- AttributeValidator

describe('AttributeValidator', function () {
    beforeEach(fn () => $this->validator = new AttributeValidator());

    it('reports each rule with the right level', function (array $data, string $level, string $fragment) {
        $issues = $this->validator->validate(['App\\SomeException' => $data]);

        expect($issues)->toHaveCount(1)
            ->and($issues[0]['level'])->toBe($level)
            ->and($issues[0]['message'])->toContain($fragment);
    })->with([
        'http code out of range' => [['http_code' => 200], 'error', 'must be 400–599'],
        'invalid log level'      => [['log_as' => 'loud'], 'error', 'not a valid PSR-3 level'],
        'unknown channel'        => [['report_to' => ['nowhere']], 'warning', 'unknown channel [nowhere]'],
        'missing translation'    => [['translated_message' => ['key' => 'missing.key']], 'warning', 'not found for locale'],
        'sensitive non-public'   => [['sensitive_non_public' => ['token']], 'warning', '$token has no effect'],
        'rate limit by code'     => [['rate_limit' => ['max' => 1, 'interval' => 1, 'by' => 'code']], 'warning', "by: 'code'"],
        'audit + dont report'    => [['audit' => ['retention' => '1 year', 'category' => 'x'], 'dont_report' => true], 'warning', '#[Audit] + #[DontReport]'],
    ]);

    it('warns that a pass-through class loses the attributes only the package reads', function () {
        $issues = $this->validator->validate([
            \Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\CodedValidationException::class => ['error_code' => ['code' => 'X', 'type' => null, 'title' => null], 'log_as' => 'info'],
        ]);

        expect($issues)->toHaveCount(1)
            ->and($issues[0]['level'])->toBe('warning')
            ->and($issues[0]['message'])->toContain('errors.pass_through')->toContain('#[ErrorCode] is ignored');
    });

    it('finds nothing to report for valid metadata', function () {
        expect($this->validator->validate(['App\\Ok' => ['http_code' => 404, 'log_as' => 'info', 'report_to' => ['stack']]]))->toBe([]);
    });
});

// ---------------------------------------------------------------- RateLimitKey

describe('RateLimitKey strategies', function () {
    beforeEach(fn () => ExceptionInspector::flushCache());

    it('groups by class, message, error code or throw location', function () {
        $a = new RuntimeException('first');
        $b = new RuntimeException('second');

        expect(RateLimitKey::for($a, 'class'))->toBe(RateLimitKey::for($b, 'class'))
            ->and(RateLimitKey::for($a, 'message'))->not->toBe(RateLimitKey::for($b, 'message'))
            ->and(RateLimitKey::for($a, 'location'))->not->toBe(RateLimitKey::for($b, 'location'))
            ->and(RateLimitKey::for(new CodedException(), 'code'))->toBe(RateLimitKey::for(new CodedException(), 'code'))
            ->and(RateLimitKey::for($a, 'code'))->toBe(RateLimitKey::for($b, 'code'));   // no #[ErrorCode] → per class
    });

    it('isolates keys per scope (reporter class)', function () {
        $e = new RuntimeException('x');

        expect(RateLimitKey::for($e, 'class', 'ReporterA'))->not->toBe(RateLimitKey::for($e, 'class', 'ReporterB'));
    });
});

// ---------------------------------------------------------------- CallableResolver

describe('CallableResolver', function () {
    it('accepts null, Closures, invokable objects and invokable class-strings', function () {
        $closure = fn () => 'closure';

        expect(CallableResolver::resolve(null, 'x'))->toBeNull()
            ->and(CallableResolver::resolve($closure, 'x'))->toBe($closure)
            ->and(CallableResolver::resolve(new InvokableFormatter(), 'x'))->toBeInstanceOf(InvokableFormatter::class)
            ->and(CallableResolver::resolve(InvokableFormatter::class, 'x'))->toBeInstanceOf(InvokableFormatter::class);
    });

    it('rejects anything else, naming the config key', function (mixed $value) {
        expect(fn () => CallableResolver::resolve($value, 'json_formatter'))
            ->toThrow(InvalidConfigurationException::class, 'errors.json_formatter');
    })->with([
        'non-invokable class' => [NotInvokable::class],
        'missing class'       => ['App\\DoesNotExist'],
        'array'               => [['not', 'callable']],
    ]);
});

// ---------------------------------------------------------------- ApiRenderer formats

describe('ApiRenderer formats', function () {
    beforeEach(fn () => ExceptionInspector::flushCache());

    /** @param array<string, mixed> $problemDetails */
    function apiRender(\Throwable $e, array $problemDetails = [], mixed $formatter = null): \Symfony\Component\HttpFoundation\Response
    {
        config()->set('errors.problem_details', $problemDetails);
        config()->set('errors.json_formatter', $formatter);

        return (new ApiRenderer((array) config('errors')))->render($e, Request::create('/api/orders/1'));
    }

    it('renders Problem Details with a type and title derived from #[ErrorCode]', function () {
        config()->set('app.url', 'https://shop.test');

        $response = apiRender(new CodedException(), ['enabled' => true]);
        $body     = json_decode((string) $response->getContent(), true);

        expect($response->getStatusCode())->toBe(422)
            ->and($response->headers->get('Content-Type'))->toBe('application/problem+json')
            ->and($body)->toMatchArray([
                'type'     => 'https://shop.test/errors/insufficient-funds',
                'title'    => 'Insufficient Funds',
                'status'   => 422,
                'detail'   => 'Not enough money.',
                'instance' => '/api/orders/1',
                'code'     => 'INSUFFICIENT_FUNDS',
                'message'  => 'Not enough money.',
            ]);
    });

    it('uses about:blank and the status text without an #[ErrorCode]', function () {
        $body = json_decode((string) apiRender(new MappedPaymentException('pay'), ['enabled' => true])->getContent(), true);

        expect($body)->toMatchArray(['type' => 'about:blank', 'title' => 'Payment Required', 'code' => 'HTTP_402']);
    });

    it('honours type_base_url, legacy_message = false and expose_context', function () {
        config()->set('errors.sanitize', ['password']);

        $body = json_decode((string) apiRender(new CodedException(), [
            'enabled'        => true,
            'type_base_url'  => 'https://docs.test/problems/',
            'legacy_message' => false,
            'expose_context' => true,
        ])->getContent(), true);

        expect($body['type'])->toBe('https://docs.test/problems/insufficient-funds')
            ->and($body)->not->toHaveKey('message')
            ->and($body['context'])->toBe(['accountId' => 7, 'password' => '[REDACTED]']);
    });

    it('lets json_formatter (an invokable class-string) build the payload, keeping the status', function () {
        $response = apiRender(new CodedException(), ['enabled' => true], InvokableFormatter::class);

        expect($response->getStatusCode())->toBe(422)
            ->and(json_decode((string) $response->getContent(), true))->toBe(['formatted' => true, 'path' => 'api/orders/1']);
    });
});

// ---------------------------------------------------------------- ExceptionInspector

describe('ExceptionInspector', function () {
    beforeEach(function () {
        ExceptionInspector::flushCache();
        app('translator')->addLines([
            'support.items_left' => ':name, only one item left (:ref)|:name, only :count items left (:ref)',
            'support.masked'     => 'Token :secret',
        ], 'en');
    });

    it('fills #[TranslatedMessage] params from properties and methods, and pluralises with choice', function () {
        expect(ExceptionInspector::translatedMessage(new ItemsLeftException()))->toBe('Ana, only 3 items left (REF-1)')
            ->and(ExceptionInspector::translatedMessage(new ItemsLeftException(count: 1)))->toBe('Ana, only one item left (REF-1)');
    });

    it('masks #[Sensitive] properties used as message params', function () {
        expect(ExceptionInspector::translatedMessage(new MaskedParamException()))->toBe('Token ****6789');
    });

    it('returns null when the translation key does not exist', function () {
        expect(ExceptionInspector::translatedMessage(new UntranslatedException()))->toBeNull();
    });

    it('takes the status from a real HttpException', function () {
        expect(ExceptionInspector::httpCode(new HttpException(503)))->toBe(503);
    });

    it('uses getCode() as the status only when http_code_from_exception_code is on, and only for 4xx/5xx', function () {
        expect(ExceptionInspector::httpCode(new RuntimeException('x', 418)))->toBe(500);

        config()->set('errors.http_code_from_exception_code', true);

        expect(ExceptionInspector::httpCode(new RuntimeException('x', 418)))->toBe(418)
            ->and(ExceptionInspector::httpCode(new RuntimeException('x', 200)))->toBe(500);
    });

    it('honours errors.default_status', function () {
        config()->set('errors.default_status', 503);

        expect(ExceptionInspector::httpCode(new RuntimeException('x')))->toBe(503);
    });
});

// ---------------------------------------------------------------- AttributeCache resilience

describe('AttributeCache resilience', function () {
    it('treats an invalid attribute on an unscanned class as "no attributes" and logs it once', function () {
        Log::spy();

        expect(app(AttributeCache::class)->for(InvalidVendorException::class))->toBe([])
            ->and(app(AttributeCache::class)->for(InvalidVendorException::class))->toBe([]);

        Log::shouldHaveReceived('critical')->once()
            ->withArgs(fn (string $message) => str_contains($message, 'invalid attribute on'));
    });

    it('still scans when the cache store is down', function () {
        Log::spy();
        $store = \Mockery::mock(\Illuminate\Contracts\Cache\Repository::class);
        $store->shouldReceive('get')->andThrow(new RuntimeException('redis down'));
        $store->shouldReceive('forever')->andThrow(new RuntimeException('redis down'));

        $cache = new AttributeCache(
            app:     $this->app,
            reader:  new AttributeReader(),
            scanner: new AttributeScanner(new AttributeReader()),
            store:   $store,
            config:  ['scan_paths' => [fixturesPath()]],
        );

        expect($cache->all())->toHaveKey(MappedPaymentException::class);
        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $message) => str_contains($message, 'could not be memoized'));
    });

    it('memoizes the scan in the cache store outside production', function () {
        $paths = [fixturesPath()];
        $make  = fn () => new AttributeCache($this->app, new AttributeReader(), new AttributeScanner(new AttributeReader()), Cache::store(), ['scan_paths' => $paths]);

        $make()->all();
        $scanner = new AttributeScanner(new AttributeReader());
        $key     = 'laravel-errors:scan:' . md5(implode('|', $scanner->resolvePaths($paths)) . ':' . $scanner->latestMtime($scanner->resolvePaths($paths)));

        expect(Cache::get($key))->toHaveKeys(['classes', 'ancestors'])
            ->and($make()->all())->toBe(Cache::get($key)['classes']);
    });
});
