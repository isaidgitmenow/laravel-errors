<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Renderers;

use Illuminate\Foundation\Exceptions\RegisterErrorViewPaths;
use Illuminate\Http\Request;
use Illuminate\View\FileViewFinder;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\ErrorPayload;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Web renderer: tries app views (errors.{status}), then Laravel views (errors::{status}) and the
 * package view (laravel-errors::error) — in that order, or reversed with web_renderer.prefer_laravel_views
 * = false — then returns null (let Laravel handle it).
 *
 * N-03: $message is escaped in fallback HTML to prevent XSS. The preferred path is to
 * return null when no views exist so Laravel's own error page renders.
 */
final class WebRenderer implements ExceptionRendererInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config = []) {}

    public function render(Throwable $e, Request $request): ?Response
    {
        $status  = ExceptionInspector::httpCode($e);
        $message = MessageResolver::public($e, $status, $this->config);

        $data = ErrorPayload::page($e, $status, $message) + [
            'context'  => app()->hasDebugModeEnabled() ? ExceptionInspector::sanitizedContext($e) : [],
        ];

        // 1. App views first (published error pages)
        if (view()->exists("errors.{$status}")) {
            return response()->view("errors.{$status}", $data, $status);
        }

        // 2-3. Laravel's default error views and the package view. Laravel registers the errors:: namespace only
        // inside Handler::renderHttpException(), which runs AFTER this callback, so register it here when missing.
        // Otherwise prefer_laravel_views would depend on whether an earlier HTTP error in the process did it.
        // An existing registration (Laravel's own, or the app's) is left alone.
        $finder = view()->getFinder();
        if (! $finder instanceof FileViewFinder || ! isset($finder->getHints()['errors'])) {
            (new RegisterErrorViewPaths())();
        }

        $candidates = ["errors::{$status}", 'laravel-errors::error'];
        if (! ($this->config['web_renderer']['prefer_laravel_views'] ?? true)) {
            $candidates = array_reverse($candidates);
        }

        foreach ($candidates as $view) {
            if (view()->exists($view)) {
                return response()->view($view, $data, $status);
            }
        }

        // 4. Return null → let Laravel handle it with its own error pages
        // This is safer than rendering raw HTML, especially for 404/403/419/405.
        return null;
    }
}
