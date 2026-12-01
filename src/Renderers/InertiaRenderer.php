<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Renderers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\ErrorPayload;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Modes: page (Inertia::render), flash (back()->with(), page when that would loop), redirect (alias for page),
 * respond (deprecated alias for page — it was never implemented).
 * Any other value (incl. the removed 'props') throws InvalidConfigurationException at boot (F-07).
 */
final class InertiaRenderer implements ExceptionRendererInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config = []) {}

    public function render(Throwable $e, Request $request): ?Response
    {
        if (! class_exists(\Inertia\Inertia::class)) {
            return null;
        }

        $status    = ExceptionInspector::httpCode($e);
        $message   = MessageResolver::public($e, $status, $this->config);
        $mode      = $this->config['inertia_mode'] ?? 'page';
        $component = $this->config['inertia_error_component'] ?? 'ErrorPage';

        $payload = ErrorPayload::page($e, $status, $message);

        return match ($mode) {
            'page', 'redirect', 'respond' => $this->page($request, $component, $payload, $status),

            'flash' => $this->flash($request, $component, $payload, $status),

            default => null,
        };
    }

    /** @param array<string, mixed> $payload */
    private function page(Request $request, string $component, array $payload, int $status): ?Response
    {
        if (! class_exists(\Inertia\Inertia::class)) {
            return null;
        }

        return \Inertia\Inertia::render($component, $payload)
            ->toResponse($request)
            ->setStatusCode($status);
    }

    /**
     * N-09: Don't set non-3xx status on redirect — browser ignores Location with 402.
     * Always use 302 for flash redirects.
     *
     * Falls back to page mode instead of redirecting when the redirect cannot carry the flash (no session)
     * or would land on the failing GET itself: either would loop (ERR_TOO_MANY_REDIRECTS).
     *
     * @param array<string, mixed> $payload
     */
    private function flash(Request $request, string $component, array $payload, int $status): ?Response
    {
        try {
            $back = back();

            if ($request->isMethod('GET') && self::sameUrl($back->getTargetUrl(), $request)) {
                return $this->page($request, $component, $payload, $status);
            }

            return $back->with('error', $payload);
        } catch (Throwable) {
            return $this->page($request, $component, $payload, $status);
        }
    }

    /**
     * Path + query normalizate, fără schemă/host (diferă în spatele unui proxy). Symfony sortează și
     * re-encodează query string-ul în fullUrl(), deci ținta trece prin aceeași normalizare.
     */
    private static function sameUrl(string $target, Request $request): bool
    {
        $back    = Request::create($target);
        $current = Request::create($request->fullUrl());

        return rtrim($back->getPathInfo(), '/') === rtrim($current->getPathInfo(), '/')
            && $back->getQueryString() === $current->getQueryString();
    }
}
