<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\ErrorHandler;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributedExceptionMapper;
use Isaidgitmenow\LaravelErrors\Tests\Fixtures\Exceptions\MappedPaymentException;

#[HttpCode(402)]
#[TranslatedMessage('srr.items', params: ['items'])]
class SrrArrayParamException extends RuntimeException
{
    /** @var list<string> */
    public array $items = ['a', 'b'];
}

describe('#[TranslatedMessage] whose translation throws', function () {
    it('keeps #[HttpCode] and falls back to the usual message instead of dropping the whole render', function () {
        app('translator')->addLines(['srr.items' => 'Items: :items'], 'en');   // array parameter → TypeError in Translator
        $request = Request::create('/api/x', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);

        $response = app(ErrorManagerInterface::class)->render(new SrrArrayParamException('Card declined'), $request);

        expect($response)->not->toBeNull()
            ->and($response->getStatusCode())->toBe(402)
            ->and($response->getData(true)['message'])->toBe('Card declined');   // #[HttpCode] → raw message (attributed)
    });
});

describe('ExceptionRendered marker', function () {
    it('never reaches the client when the app replaces the respond() slot after ErrorHandler::handle()', function () {
        config()->set('errors.scan_paths', [dirname(__DIR__) . '/Fixtures/Exceptions']);
        config()->set('errors.integrate_with_laravel.map_http_code', true);
        app()->forgetInstance(AttributeCache::class);
        app(AttributedExceptionMapper::class)->flush();
        ExceptionInspector::flushCache();

        $handler = app(ExceptionHandler::class);
        ErrorHandler::handle(new Exceptions($handler));
        (new Exceptions($handler))->respond(fn ($response) => $response);   // e.g. the Inertia docs' respond() hook

        $request  = Request::create('/api/x', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $handler->render($request, new MappedPaymentException('x'));

        expect($response->getStatusCode())->toBe(402)
            ->and($response->headers->has('X-Laravel-Errors-Rendered'))->toBeFalse();
    });
});

describe('make:error / ddd:error --report-env', function () {
    afterEach(fn () => (new Filesystem())->deleteDirectory(app_path('Exceptions')));

    it('warns when the global --env option is used for #[ReportTo] environments', function () {
        $this->artisan('make:error', ['name' => 'SrrEnvProbe', '--report' => 'slack', '--env' => 'production'])
            ->expectsOutputToContain('Use --report-env instead')
            ->assertSuccessful();

        expect(file_get_contents(app_path('Exceptions/SrrEnvProbe.php')))
            ->toContain("#[ReportTo('slack')]")
            ->not->toContain('environments:');
    });

    it('does not warn for --report-env', function () {
        $this->artisan('make:error', ['name' => 'SrrEnvOk', '--report' => 'slack', '--report-env' => 'production'])
            ->doesntExpectOutputToContain('Use --report-env instead')
            ->assertSuccessful();

        expect(file_get_contents(app_path('Exceptions/SrrEnvOk.php')))
            ->toContain("#[ReportTo('slack', environments: ['production'])]");
    });
});

describe('scan memo fingerprint', function () {
    beforeEach(function () {
        $this->dir = sys_get_temp_dir() . '/laravel-errors-fp-' . uniqid();
        (new Filesystem())->ensureDirectoryExists($this->dir);
        file_put_contents("{$this->dir}/Old.php", '<?php');
        file_put_contents("{$this->dir}/New.php", '<?php');
        touch("{$this->dir}/Old.php", time() - 3600);   // the newest file keeps max(mtime) unchanged below
        clearstatcache();
    });

    afterEach(fn () => (new Filesystem())->deleteDirectory($this->dir));

    it('changes when a file that is not the newest is deleted', function () {
        $scanner = app(\Isaidgitmenow\LaravelErrors\Support\AttributeScanner::class);
        $before  = $scanner->fingerprint([$this->dir]);

        unlink("{$this->dir}/Old.php");
        clearstatcache();

        expect($scanner->fingerprint([$this->dir]))->not->toBe($before);
    });

    it('changes when a file with an old mtime is added', function () {
        $scanner = app(\Isaidgitmenow\LaravelErrors\Support\AttributeScanner::class);
        $before  = $scanner->fingerprint([$this->dir]);

        file_put_contents("{$this->dir}/Copied.php", '<?php');
        touch("{$this->dir}/Copied.php", time() - 7200);   // cp -p / unzip keep the original mtime
        clearstatcache();

        expect($scanner->fingerprint([$this->dir]))->not->toBe($before);
    });
});

describe('errors:cache write', function () {
    it('replaces the cache file atomically, leaving no temporary files behind', function () {
        config()->set('errors.scan_paths', [dirname(__DIR__) . '/Fixtures/Exceptions']);
        $dir    = app()->bootstrapPath('cache');
        $before = glob("{$dir}/*") ?: [];

        try {
            $this->artisan('errors:cache')->assertSuccessful();

            $cached = require "{$dir}/errors.php";
            expect($cached['version'])->toBe(AttributeCache::VERSION)
                ->and($cached['classes'])->toHaveKey(MappedPaymentException::class)
                ->and(array_diff(glob("{$dir}/*") ?: [], $before, ["{$dir}/errors.php"]))->toBe([]);
        } finally {
            @unlink("{$dir}/errors.php");
        }
    });
});

describe('generic fallback message', function () {
    it('uses the application translation, then the status text', function () {
        config()->set('errors.error_id.in_message', false);
        $resolve = fn () => \Isaidgitmenow\LaravelErrors\Support\MessageResolver::public(new RuntimeException('secret'), 500, (array) config('errors'));

        expect($resolve())->toBe('Internal Server Error');

        app('translator')->addLines(['errors.http.500' => 'Ceva n-a mers.'], 'en');   // errors.fallback_message_prefix = errors.http
        expect($resolve())->toBe('Ceva n-a mers.');
    });
});
