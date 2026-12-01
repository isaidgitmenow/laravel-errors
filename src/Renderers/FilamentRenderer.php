<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Renderers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\CallableResolver;
use Isaidgitmenow\LaravelErrors\Support\ErrorPayload;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * F-16: JSON doar pentru X-Livewire/ajax()/wantsJson(), altfel null → pagina HTML.
 */
final class FilamentRenderer implements ExceptionRendererInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config = []) {}

    public function render(Throwable $e, Request $request): ?Response
    {
        $status  = ExceptionInspector::httpCode($e);
        $message = MessageResolver::public($e, $status, $this->config);

        $interactive = $request->hasHeader('X-Livewire') || $request->ajax() || $request->wantsJson();

        if (($handler = CallableResolver::resolve($this->config['filament_handler'] ?? null, 'filament_handler')) !== null) {
            $handler($e, $request);
        } elseif ($interactive) {
            // Default: Filament notification. Only when the page stays on screen: on a full-page request the error page
            // renders instead, and the flashed notification would pop up on the user's NEXT page.
            try {
                if (class_exists(\Filament\Notifications\Notification::class)) {
                    \Filament\Notifications\Notification::make()
                        ->title($message)
                        ->danger()
                        ->send();
                }
            } catch (Throwable) {
                // Notification requires session; may fail in some contexts
            }
        }

        // F-16: JSON only for AJAX/Livewire requests, otherwise let HTML page render
        if (! $interactive) {
            return null;
        }

        return response()->json(ErrorPayload::legacyJson($e, $status, $message), $status);
    }
}
