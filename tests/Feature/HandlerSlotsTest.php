<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Symfony\Component\HttpFoundation\Response;
use RuntimeException;

describe('HandlerSlots', function () {
    it('executes respond hooks and modifies the response', function () {
        $slots = app(HandlerSlots::class);
        
        $slots->onRespond(function (Response $response, \Throwable $e, Request $req) {
            $response->headers->set('X-Test-Hook', 'hooked');
            return $response;
        });

        $response = new Response();
        $e = new RuntimeException();
        $request = Request::create('/test');

        $result = $slots->runRespond($response, $e, $request);

        expect($result->headers->get('X-Test-Hook'))->toBe('hooked');
    });

    it('returns the same response if respond hook returns void', function () {
        $slots = app(HandlerSlots::class);
        
        $slots->onRespond(function (Response $response, \Throwable $e, Request $req) {
            $response->headers->set('X-Test-Void', 'voided');
            // no return
        });

        $response = new Response();
        $e = new RuntimeException();
        $request = Request::create('/test');

        $result = $slots->runRespond($response, $e, $request);

        expect($result)->toBe($response);
        expect($result->headers->get('X-Test-Void'))->toBe('voided');
    });

    it('evaluates shouldRenderJson callbacks correctly', function () {
        $slots = app(HandlerSlots::class);
        
        // Default returns null
        $e = new RuntimeException();
        $request = Request::create('/test');
        expect($slots->shouldRenderJson($request, $e))->toBeFalse();

        $slots->onRenderJson(function (Request $req, \Throwable $e) {
            return $req->hasHeader('X-Force-Json');
        });

        $jsonRequest = Request::create('/test', 'GET', [], [], [], ['HTTP_X_FORCE_JSON' => 'true']);
        
        expect($slots->shouldRenderJson($jsonRequest, $e))->toBeTrue();
        expect($slots->shouldRenderJson($request, $e))->toBeFalse(); // Not null because it was explicitly false
    });

    it('emits ExceptionRendered in runRespond only for responses the package did not render', function () {
        \Illuminate\Support\Facades\Event::fake([\Isaidgitmenow\LaravelErrors\Events\ExceptionRendered::class]);
        $slots   = app(HandlerSlots::class);
        $request = Request::create('/test');

        $ours = new Response();
        $slots->markRendered($ours);
        $slots->runRespond($ours, new RuntimeException(), $request);
        \Illuminate\Support\Facades\Event::assertNotDispatched(\Isaidgitmenow\LaravelErrors\Events\ExceptionRendered::class);

        $slots->runRespond(new Response(), new RuntimeException(), $request);
        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\Isaidgitmenow\LaravelErrors\Events\ExceptionRendered::class, 1);
    });
});
