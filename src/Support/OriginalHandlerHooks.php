<?php
// file: src/Support/OriginalHandlerHooks.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Closure;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Exceptions\ReportableHandler;
use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

/**
 * Cu map_http_code activ, Handler-ul Laravel vede wrapper-ul (AttributedHttpException), nu clasa aplicației.
 * Toate verificările instanceof / tipul primului parametru ar rata clasa originală:
 *
 *   class Quiet extends DomainException implements ShouldntReport {}     // Laravel: niciodată raportată
 *   class Missing extends NotFoundHttpException {}                        // Laravel: $internalDontReport
 *   $exceptions->dontReport([PaymentFailed::class]);
 *   $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof PaymentFailed);
 *   $exceptions->report(fn (PaymentFailed $e) => ...);
 *   $exceptions->render(fn (PaymentFailed $e, Request $r) => ...);
 *
 * Podurile de aici reaplică toate acestea pe original(). Listele sunt citite la RUNTIME, deci prind și hook-urile
 * înregistrate după ErrorHandler::handle(). Pentru report()/render() există câte un pod ÎNAINTE și unul DUPĂ
 * callback-ul pachetului, ca fiecare callback al aplicației să ruleze în aceeași poziție ca fără mapare.
 * level() și throttle() NU sunt transmise: folosiți #[LogAs] / #[RateLimit] pe clasă.
 */
final class OriginalHandlerHooks
{
    /** Podul de dontReport — rulează în shouldntReport(), înainte de throttle și de orice reporter. */
    public static function registerDontReport(Exceptions $exceptions): void
    {
        $handler = $exceptions->handler;
        $bridge  = null;

        $bridge = function (Throwable $e) use ($handler, &$bridge): bool {
            if (! $e instanceof AttributedHttpException) {
                return false;
            }

            $original = $e->original();

            // Ce Laravel ar fi ignorat oricum pentru original: ShouldntReport și $internalDontReport (HttpException...).
            if ($original instanceof ShouldntReport) {
                return true;
            }

            foreach ([...self::read($handler, 'dontReport'), ...self::read($handler, 'internalDontReport')] as $type) {
                if (is_string($type) && $original instanceof $type) {
                    return true;
                }
            }

            foreach (self::read($handler, 'dontReportCallbacks') as $callback) {
                if ($callback === $bridge || ! $callback instanceof Closure || ! self::accepts($callback, $original)) {
                    continue;
                }
                if ($callback($original) === true) {
                    return true;
                }
            }

            return false;
        };

        $exceptions->dontReportWhen($bridge);
    }

    /**
     * Podul de report(). $anchor întoarce callback-ul pachetului (ReportableHandler): podul `before` rulează
     * callback-urile aplicației înregistrate înaintea lui, podul de după — pe cele înregistrate după.
     *
     * @param Closure(): mixed $anchor
     */
    public static function registerReport(Exceptions $exceptions, Closure $anchor, bool $before): void
    {
        $handler = $exceptions->handler;

        $exceptions->report(function (AttributedHttpException $e) use ($handler, $anchor, $before): ?bool {
            $original = $e->original();

            foreach (self::slice(self::read($handler, 'reportCallbacks'), $anchor(), $before) as $callback) {
                // Deja rulat de Laravel pe wrapper (inclusiv podurile), sau nu e pentru clasa originală.
                if (! $callback instanceof ReportableHandler || $callback->handles($e) || ! $callback->handles($original)) {
                    continue;
                }
                if ($callback($original) === false) {
                    return false;   // ->stop() sau `return false` în callback: Laravel nu mai continuă
                }
            }

            return null;
        });
    }

    /**
     * Podul de render(), cu aceeași împărțire înainte/după callback-ul pachetului.
     *
     * @param Closure(): mixed $anchor
     */
    public static function registerRender(Exceptions $exceptions, Closure $anchor, bool $before): void
    {
        $handler = $exceptions->handler;

        $exceptions->render(function (AttributedHttpException $e, Request $request) use ($handler, $anchor, $before): mixed {
            $original = $e->original();

            foreach (self::slice(self::read($handler, 'renderCallbacks'), $anchor(), $before) as $callback) {
                if (! $callback instanceof Closure) {
                    continue;
                }
                $types = self::parameterTypes($callback);
                // Netipat: Laravel nu-l potrivește niciodată. Tipat pe wrapper/Throwable: Laravel l-a rulat deja.
                if ($types === [] || self::matches($types, $e) || ! self::matches($types, $original)) {
                    continue;
                }
                $response = $callback($original, $request);
                if ($response !== null) {
                    return $response;
                }
            }

            return null;
        });
    }

    /**
     * Callback-urile dinaintea ($before) sau de după ancoră. Fără ancoră (nu se întâmplă): toate, o singură dată.
     *
     * @param  array<array-key, mixed> $callbacks
     * @return list<mixed>
     */
    private static function slice(array $callbacks, mixed $anchor, bool $before): array
    {
        $callbacks = array_values($callbacks);
        $index     = $anchor === null ? false : array_search($anchor, $callbacks, true);

        if ($index === false) {
            return $before ? $callbacks : [];
        }

        return $before ? array_slice($callbacks, 0, (int) $index) : array_slice($callbacks, (int) $index + 1);
    }

    /** @return array<array-key, mixed> */
    private static function read(Handler $handler, string $property): array
    {
        return (array) (fn () => property_exists($this, $property) ? $this->{$property} : [])->call($handler);
    }

    private static function accepts(Closure $callback, Throwable $e): bool
    {
        $types = self::parameterTypes($callback);

        return $types === [] || self::matches($types, $e);
    }

    /** @param list<string> $types */
    private static function matches(array $types, Throwable $e): bool
    {
        foreach ($types as $type) {
            if (is_a($e, $type)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string>  clasele din tipul primului parametru; [] pentru netipat / mixed / fără parametri */
    private static function parameterTypes(Closure $callback): array
    {
        $param = (new ReflectionFunction($callback))->getParameters()[0] ?? null;
        $type  = $param?->getType();

        $named = match (true) {
            $type instanceof ReflectionNamedType => [$type],
            $type instanceof ReflectionUnionType => $type->getTypes(),
            default                              => [],
        };

        $out = [];
        foreach ($named as $t) {
            if ($t instanceof ReflectionNamedType && ! $t->isBuiltin()) {
                $out[] = $t->getName();
            }
        }

        return $out;
    }
}
