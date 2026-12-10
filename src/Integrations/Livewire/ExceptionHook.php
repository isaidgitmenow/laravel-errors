<?php
// file: src/Integrations/Livewire/ExceptionHook.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Integrations\Livewire;

use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\ErrorIdentity;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Livewire\ComponentHook;
use Throwable;

final class ExceptionHook extends ComponentHook
{
    private bool $inAction = false;

    /** Faza „acțiune": Livewire apelează call() înaintea metodei și închiderea returnată după (și după o excepție oprită). */
    /** @param array<array-key, mixed> $params */
    public function call(string $method, array $params, mixed $returnEarly): \Closure
    {
        $this->inAction = true;

        return fn () => $this->inAction = false;
    }

    public function exception(Throwable $e, callable $stopPropagation): void
    {
        $inAction       = $this->inAction;
        $this->inAction = false;                     // reset independent de închiderea de după acțiune

        if (config('errors.livewire_mode', 'hook') !== 'hook') {
            return;
        }
        if (app(ErrorManagerInterface::class)->isPassThrough($e)) {
            return;                                  // ValidationException etc. → Livewire le tratează nativ
        }
        if (config('errors.respect_debug_mode', true) && app()->hasDebugModeEnabled()) {
            // Debug: excepția nu e oprită aici, ca dezvoltatorul să vadă mesajul brut și raportul Laravel complet.
            // NU apare Ignition: LivewireDetector e InteractiveContextDetector, deci ErrorManager păstrează controlul
            // și LivewireRenderer întoarce payload-ul JSON (docs/03-renderers.md, livewire_mode 'hook').
            return;
        }
        if (! $inAction) {
            return;                                  // mount/hydrate/render: lăsăm să propage → Handler raportează + fallback JSON
        }

        report($e);                                  // DOAR aici oprim propagarea → nu mai ajunge la Handler → raportăm explicit

        $status  = ExceptionInspector::httpCode($e);
        $message = MessageResolver::public($e, $status, (array) config('errors', []));

        $this->component->dispatch('laravel-errors:error',
            status:  $status,
            message: $message,
            errorId: ErrorIdentity::for($e),
            code:    ExceptionInspector::errorCode($e),
        );

        if ($this->isFilamentPanel()) {
            // dehydrate rulează normal → Filament emite notificationsSent → notificarea apare în acest round-trip.
            // Ca în FilamentRenderer: notificarea e un bonus (cere sesiune) — o eroare aici ar înlocui excepția reală,
            // deja raportată, iar evenimentul laravel-errors:error a plecat oricum.
            try {
                \Filament\Notifications\Notification::make()->title($message)->danger()->send();
            } catch (Throwable $failure) {
                CriticalLog::once('laravel-errors Filament notification failed', $failure, ['for' => $e::class]);
            }
        }

        $stopPropagation();
    }

    /**
     * Componenta rulează pe o pagină a unui panou Filament (pagini, widget-uri, relation managers)?
     * Un panou curent nu ajunge: Filament 3 face panoul default „curent" la înregistrare, deci pe ORICE request —
     * o componentă Livewire din afara panoului ar primi o notificare pusă în sesiune, care apare abia pe pagina
     * următoare. Aceeași regulă ca FilamentDetector: calea panoului, comparată cu pagina pe care e montată
     * componenta (Livewire::originalPath(), nu `livewire/update`).
     */
    private function isFilamentPanel(): bool
    {
        if (! class_exists(\Filament\Facades\Filament::class)) {
            return false;
        }

        try {
            $panel = \Filament\Facades\Filament::getCurrentPanel();
            if ($panel === null) {
                return false;
            }

            $panelPath = trim((string) $panel->getPath(), '/');
            if ($panelPath === '') {
                return true;   // panou la rădăcină: toate paginile îi aparțin
            }

            // Pe un request livewire/update: calea paginii pe care a fost montată componenta (memo din snapshot).
            $pagePath = trim((string) app(\Livewire\LivewireManager::class)->originalPath(), '/');

            return $pagePath === $panelPath || str_starts_with($pagePath . '/', $panelPath . '/');
        } catch (Throwable) {
            return false;
        }
    }
}
