<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributeReader;
use Isaidgitmenow\LaravelErrors\Support\AttributeScanner;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Symfony\Component\HttpFoundation\Response;

describe('respond slot', function () {
    it('returns the rendered response when building the ExceptionRendered event fails', function () {
        // Production + integration on + no bootstrap/cache/errors.php: every attribute read throws (outside artisan).
        $this->app->detectEnvironment(fn () => 'production');
        app()->instance(AttributeCache::class, new AttributeCache(
            app:     $this->app,
            reader:  new AttributeReader(),
            scanner: new AttributeScanner(new AttributeReader()),
            store:   Cache::store(),
            config:  ['integrate_with_laravel' => ['map_http_code' => true]],
        ));
        // isPassThrough() must say "ours" for the slot to build the event; the real one would read attributes too.
        app()->instance(ErrorManagerInterface::class, new class implements ErrorManagerInterface {
            public function report(Throwable $e): bool { return true; }
            public function render(Throwable $e, Request $request): ?Response { return null; }
            public function isPassThrough(Throwable $e): bool { return false; }
            public function addPassThrough(string $exceptionClass): void {}
            public function addContext(string $detector, string $renderer): static { return $this; }
            public function addReporter(string $reporter): static { return $this; }
        });
        ExceptionInspector::flushCache();
        Log::spy();

        $response = new Response('page', 500);
        $result   = app(HandlerSlots::class)->runRespond($response, new RuntimeException('x'), Request::create('/'));

        expect($result)->toBe($response)->and($result->getContent())->toBe('page');
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'respond slot failed'));
    });
});

describe('classes registered at runtime', function () {
    it('logs a reporter added with addReporter() that does not implement the contract', function () {
        Log::spy();
        app(ErrorManagerInterface::class)->addReporter(stdClass::class);   // @phpstan-ignore argument.type

        app(ErrorManagerInterface::class)->report(new RuntimeException('x'));

        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'does not implement its contract')
            && str_contains($message, 'stdClass'));
    });

    it('logs a detector added with addContext() that does not implement the contract, and keeps matching', function () {
        Log::spy();
        app(ErrorManagerInterface::class)->addContext(stdClass::class, \Isaidgitmenow\LaravelErrors\Renderers\ApiRenderer::class);   // @phpstan-ignore argument.type

        $response = app(ErrorManagerInterface::class)->render(
            new RuntimeException('x'),
            Request::create('/api/orders', server: ['HTTP_ACCEPT' => 'application/json']),
        );

        expect($response?->getStatusCode())->toBe(500);   // ApiDetector from the config still matched
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'stdClass'));
    });
});
