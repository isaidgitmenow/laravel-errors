<?php
// file: src/Support/HandlerSlots.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Events\ExceptionRendered;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakMap;

/**
 * Handler::respondUsing() și Handler::shouldRenderJsonWhen() sunt câte UN slot: ultimul apel câștigă, tăcut.
 * Pachetul deține sloturile și compune: pipeline-ul intern + închiderile înregistrate de aplicație.
 */
final class HandlerSlots
{
    /** @var list<Closure(Response, Throwable, Request): ?Response> */
    private array $respond = [];

    /** @var list<Closure(Request, Throwable): ?bool> */
    private array $json = [];

    /**
     * Răspunsurile construite de ErrorManager::render(), care a emis deja ExceptionRendered. WeakMap, nu un header:
     * un respond() al aplicației înregistrat după ErrorHandler::handle() înlocuiește slotul, iar un header-marker
     * n-ar mai fi eliminat și ar ajunge la client.
     *
     * @var WeakMap<Response, true>
     */
    private WeakMap $rendered;

    /** Config prin Repository (citire lazy — F-21: testele fac config()->set() după ce Handler-ul e rezolvat). */
    public function __construct(
        private readonly Repository $config,
        private readonly Dispatcher $events,
    ) {
        $this->rendered = new WeakMap();
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config->get("errors.{$key}", $default);
    }

    private function dispatch(object $event): void
    {
        try {
            $this->events->dispatch($event);
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors event listener failed', $failure, ['event' => $event::class]);
        }
    }

    public function onRespond(Closure $callback): void
    {
        $this->respond[] = $callback;
    }

    public function onRenderJson(Closure $callback): void
    {
        $this->json[] = $callback;
    }

    /** Apelat de ErrorManager::render() pe răspunsurile proprii, ca să nu emitem ExceptionRendered de două ori. */
    public function markRendered(Response $response): void
    {
        $this->rendered[$response] = true;
    }

    public function runRespond(Response $response, Throwable $e, Request $request): Response
    {
        // Răspunsurile construite de utilizator (HttpResponseException, ValidationException) nu se ating.
        // Suntem după randare: o excepție aici ar înlocui răspunsul deja construit → default sigur + CriticalLog.
        try {
            $ours = ! app(ErrorManagerInterface::class)->isPassThrough($e);
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors respond slot failed', $failure, ['for' => $e::class]);
            $ours = false;
        }

        // Același motiv: error_id și Retry-After sunt un bonus, răspunsul deja construit trebuie să plece oricum.
        try {
            if ($ours && $this->cfg('error_id.enabled', true)) {
                $this->injectErrorId($response, $e);   // modifică răspunsul pe loc
            }
            if ($ours && ($retry = ExceptionInspector::retryAfter($e)) !== null && ! $response->headers->has('Retry-After')) {
                $response->headers->set('Retry-After', (string) $retry);   // acoperă toate căile de randare, nu doar clasele mapate
            }
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors respond slot failed', $failure, ['for' => $e::class]);
        }

        $renderedByPackage = isset($this->rendered[$response]);
        unset($this->rendered[$response]);

        if ($ours && ! $renderedByPackage) {
            // Laravel a randat (renderele noastre au întors null / n-au fost atinse): emitem noi evenimentul.
            // Argumentele (subject(), error_id) se calculează ÎNAINTE de dispatch() și de try-ul lui: tot aici în try.
            try {
                $event = new ExceptionRendered(
                    exception: ExceptionInspector::subject($e),
                    errorId:   ErrorIdentity::for($e),
                    response:  $response,
                    renderer:  null,
                    context:   'laravel',
                );
            } catch (Throwable $failure) {
                CriticalLog::once('laravel-errors respond slot failed', $failure, ['for' => $e::class]);
                $event = null;
            }
            if ($event !== null) {
                $this->dispatch($event);
            }
        }

        foreach ($this->respond as $cb) {
            $response = $cb($response, $e, $request) ?? $response;
        }

        return $response;
    }

    public function shouldRenderJson(Request $request, Throwable $e): bool
    {
        foreach ($this->json as $cb) {
            $decision = $cb($request, $e);
            if ($decision !== null) {
                return (bool) $decision;   // prima închidere care decide, câștigă
            }
        }

        if ($request->expectsJson()) {
            return true;
        }

        foreach ((array) $this->cfg('api_prefixes', ['api']) as $prefix) {
            $prefix = trim((string) $prefix, '/');
            if ($prefix !== '' && $request->is($prefix, $prefix . '/*')) {
                return true;
            }
        }

        return false;
    }

    private function injectErrorId(Response $response, Throwable $e): Response
    {
        $id     = ErrorIdentity::for($e);
        $header = (string) $this->cfg('error_id.header', 'X-Error-Id');
        $key    = (string) $this->cfg('error_id.payload_key', 'error_id');

        $response->headers->set($header, $id);

        // Doar într-un obiect JSON: o listă (`[{...}]`) ar deveni `{"0":{...},"error_id":...}` și ar strica clienții.
        // getData() (fără assoc) distinge `{}` de `[]`, pe care getData(true) le întoarce identic.
        if ($response instanceof JsonResponse && is_object($response->getData())) {
            $data = $response->getData(true);
            if (is_array($data) && ! array_key_exists($key, $data)) {
                $response->setData($data + [$key => $id]);
            }
        }

        return $response;
    }
}
