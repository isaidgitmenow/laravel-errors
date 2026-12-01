<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Detectors\ApiDetector;
use Isaidgitmenow\LaravelErrors\ErrorManager;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Renderers\ApiRenderer;

// Fixtures

#[WithContext(['user_id', 'order_id'])]
class ContextualManagerException extends RuntimeException
{
    public int $user_id = 99;
    public string $order_id = 'ORD-001';
}

#[WithContext(['api_token'])]
class SensitiveContextException extends RuntimeException
{
    public string $api_token = 'super-secret-token';
}

#[RateLimit(max: 2, intervalInMinutes: 1)]
class RateLimitedManagerException extends RuntimeException {}

/** Counts report() calls — LogReporter only handles #[ReportTo] exceptions, so it can't count everything. */
class CountingManagerReporter implements \Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface
{
    public static int $count = 0;

    public function shouldReport(Throwable $e): bool { return true; }

    public function report(Throwable $e): bool { self::$count++; return true; }
}

beforeEach(function () {
    ExceptionInspector::flushCache();
    Cache::flush();
});

describe('Fix #1: Laravel Context Injection', function () {

    it('injects WithContext data into Laravel Context on report', function () {
        $manager = new ErrorManager(config: [
            'pass_through' => [],
            'reporters'    => [],
            'sanitize'     => [],
        ]);

        $e = new ContextualManagerException('test');
        $manager->report($e);

        $contextData = Context::get('errors');
        expect($contextData)->toBeArray();
        expect($contextData[0]['context'])->toBe(['user_id' => 99, 'order_id' => 'ORD-001']);
    });

    it('sanitizes sensitive data before injecting into Laravel Context', function () {
        $manager = new ErrorManager(config: [
            'pass_through' => [],
            'reporters'    => [],
            'sanitize'     => ['api_token'],
        ]);

        $e = new SensitiveContextException('test');
        $manager->report($e);

        $contextData = Context::get('errors');
        expect($contextData[0]['context']['api_token'])->toBe('[REDACTED]');
    });

    it('does not inject context when WithContext returns no data', function () {
        $manager = new ErrorManager(config: [
            'pass_through' => [],
            'reporters'    => [],
            'sanitize'     => [],
        ]);

        // RuntimeException has no #[WithContext] attribute
        $manager->report(new RuntimeException('no context'));

        // Should push empty context
        $contextData = Context::get('errors');
        expect($contextData[0]['context'])->toBe([]);
    });

});

describe('Fix #2: LaravelErrors Facade', function () {

    it('resolves ErrorManager through facade', function () {
        $manager = \Isaidgitmenow\LaravelErrors\Facades\LaravelErrors::getFacadeRoot();
        expect($manager)->toBeInstanceOf(\Isaidgitmenow\LaravelErrors\ErrorManager::class);
    });

    it('can addContext via facade', function () {
        \Isaidgitmenow\LaravelErrors\Facades\LaravelErrors::addContext(
            ApiDetector::class,
            ApiRenderer::class,
        );

        $request = Request::create('/api/test', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = \Isaidgitmenow\LaravelErrors\Facades\LaravelErrors::render(new RuntimeException('facade test'), $request);

        expect($response)->not->toBeNull();
        expect($response->getStatusCode())->toBe(500);
    });

});

describe('Fix #3: Automatic RateLimitedReporter Wrapping', function () {

    it('applies rate limiting automatically when exception has #[RateLimit]', function () {
        CountingManagerReporter::$count = 0;

        $manager = new ErrorManager(config: [
            'pass_through' => [],
            'reporters'    => [CountingManagerReporter::class],
            'sanitize'     => [],
        ]);

        $e = new RateLimitedManagerException('Rate limited');

        // First 2 should go through (max: 2)
        $manager->report($e);
        $manager->report($e);
        // Third should be suppressed by RateLimitedReporter
        $manager->report($e);

        expect(CountingManagerReporter::$count)->toBe(2);
    });

    it('does not wrap reporters when no #[RateLimit] attribute is set', function () {
        CountingManagerReporter::$count = 0;

        $manager = new ErrorManager(config: [
            'pass_through' => [],
            'reporters'    => [CountingManagerReporter::class],
            'sanitize'     => [],
        ]);

        $e = new RuntimeException('No rate limit');

        // All 5 should pass through
        $manager->report($e);
        $manager->report($e);
        $manager->report($e);
        $manager->report($e);
        $manager->report($e);

        expect(CountingManagerReporter::$count)->toBe(5);
    });

});

describe('Fix #4: DataSanitizer in LogReporter', function () {

    it('redacts sensitive WithContext data from log output', function () {
        Log::spy();

        config(['errors.sanitize' => ['api_token']]);

        $reporter = new \Isaidgitmenow\LaravelErrors\Reporters\LogReporter();

        $reporter->report(new SensitiveContextException('Sensitive data test'));

        Log::shouldHaveReceived('log')
            ->once()
            ->withArgs(function (string $level, string $message, array $context) {
                return $context['error_context']['api_token'] === '[REDACTED]';
            });
    });

});
