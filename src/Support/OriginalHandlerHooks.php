<?php
// file: src/Support/OriginalHandlerHooks.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Closure;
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
 * Toate verificările instanceof / tipul primului parametru ale hook-urilor aplicației ar rata clasa originală:
 *
 *   $exceptions->dontReport([PaymentFailed::class]);
 *   $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof PaymentFailed);
 *   $exceptions->report(fn (PaymentFailed $e) => ...);
 *   $exceptions->render(fn (PaymentFailed $e, Request $r) => ...);
 *
 * Această clasă înregistrează câte un pod pentru fiecare tip de hook, care reaplică hook-urile aplicației pe
 * original(). Listele sunt citite la RUNTIME, deci prind și hook-urile înregistrate după ErrorHandler::handle().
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

            foreach (self::read($handler, 'dontReport') as $type) {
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

    /** Podul de report() — se înregistrează DUPĂ callback-ul pachetului, ca ordinea să fie cea fără mapare. */
    public static function registerReport(Exceptions $exceptions): void
    {
        $handler = $exceptions->handler;

        $exceptions->report(function (AttributedHttpException $e) use ($handler): ?bool {
            $original = $e->original();

            foreach (self::read($handler, 'reportCallbacks') as $callback) {
                // Deja rulat de Laravel pe wrapper (inclusiv acest pod), sau nu e pentru clasa originală.
                if (! $callback instanceof ReportableHandler || $callback->handles($e) || ! $callback->handles($original)) {
                    continue;
                }
                if ($callback($original) === false) {
                    return false;   // ->stop() sau `return false` în callback: Laravel nu mai loghează
                }
            }

            return null;
        });
    }

    /** Podul de render() — după render-ul pachetului, din același motiv (paritate cu ordinea fără mapare). */
    public static function registerRender(Exceptions $exceptions): void
    {
        $handler = $exceptions->handler;

        $exceptions->render(function (AttributedHttpException $e, Request $request) use ($handler): mixed {
            $original = $e->original();

            foreach (self::read($handler, 'renderCallbacks') as $callback) {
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
