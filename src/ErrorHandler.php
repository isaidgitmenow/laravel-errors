<?php
// file: src/ErrorHandler.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Lottery;
use Illuminate\Validation\ValidationException;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Renderers\ValidationProblemRenderer;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributedExceptionMapper;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\ErrorIdentity;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Isaidgitmenow\LaravelErrors\Support\OriginalHandlerHooks;
use Isaidgitmenow\LaravelErrors\Support\RateLimitKey;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Singurul punct de contact cu Handler-ul Laravel. Ordinea și semantica: §1.1.
 *
 *   ->withExceptions(fn (Exceptions $e) => ErrorHandler::handle($e))
 */
final class ErrorHandler
{
    public static function handle(Exceptions $exceptions): void
    {
        $config = (array) config('errors', []);
        $flags  = (array) ($config['integrate_with_laravel'] ?? []);
        $cache  = app(AttributeCache::class);
        $slots  = app(HandlerSlots::class);

        // 1. map() PER CLASĂ pentru orice clasă cu http_code | translated_message | error_code.
        //    Nu o închidere pe Throwable: s-ar înregistra cu cheia Throwable și, fiind prima potrivire,
        //    ar bloca toate map()-urile aplicației.
        //    Sărite: clasele din errors.pass_through (Laravel le tratează singur; wrap() nu le-ar împacheta oricum) și
        //    clasele pe care aplicația le-a mapat deja, direct sau printr-o clasă părinte — Handler::map() ține o singură
        //    mapare per clasă și ar suprascrie-o, iar Handler::mapException() folosește PRIMA potrivire is_a().
        //    Un map() al aplicației înregistrat DUPĂ handle() ar veni după intrările noastre: îl căutăm la runtime.
        if ($flags['map_http_code'] ?? false) {
            $mapper      = app(AttributedExceptionMapper::class);
            $mapper->useHandler($exceptions->handler);
            $appMapped   = array_keys(self::handlerProperty($exceptions, 'exceptionMap'));
            $passThrough = (array) ($config['pass_through'] ?? []);
            $ours        = [];
            foreach ($cache->classesWith('http_code', 'translated_message', 'error_code') as $class) {
                if (self::isA($class, $appMapped) || self::isA($class, $passThrough)) {
                    continue;
                }
                $ours[$class] = true;
                $exceptions->map($class, static function (Throwable $e) use ($mapper, $exceptions, &$ours): Throwable {
                    $appMapper = self::appMapperFor($exceptions, $e, $ours);

                    return $appMapper !== null ? $appMapper($e) : $mapper->wrap($e);
                });
            }
        }

        // 2. #[DontReport]. Împachetate → SuppressedAttributedHttpException implements ShouldntReport (nativ).
        //    Restul → dontReportWhen() pe lista claselor, verificat PER INSTANȚĂ: o subclasă cu #[Audit] a unui
        //    părinte #[DontReport] trebuie să ajungă în pipeline-ul nostru (dontReport([...]) ar suprima-o prin instanceof).
        //    Clasele mapate rămân în listă: wrapper-ul nu e instanceof clasa originală, deci callback-ul nu-l atinge,
        //    dar prinde excepțiile pe care wrap() le lasă neîmpachetate (Responsable, pass-through, mapare eșuată).
        if ($flags['dont_report'] ?? false) {
            $plain = [];
            foreach ($cache->classesWith('dont_report') as $class) {
                if (! isset($cache->for($class)['audit'])) {
                    $plain[] = $class;
                }
            }
            if ($plain !== [] && method_exists($exceptions, 'dontReportWhen')) {
                $exceptions->dontReportWhen(static function (Throwable $e) use ($plain): bool {
                    foreach ($plain as $class) {
                        if ($e instanceof $class) {
                            return ExceptionInspector::audit($e) === null;
                        }
                    }

                    return false;
                });
            } elseif ($plain !== []) {
                // Laravel 11 nu are dontReportWhen(). dontReport([...]) ar suprima prin instanceof și o subclasă #[Audit].
                // Singurul hook per instanță din shouldntReport() pe Laravel 11 e throttle(): un Lottery al cărui
                // rezultat e mereu `false` înseamnă „nu raporta" (shouldntReport() întoarce ! $lottery($e)).
                // Handler::throttle() folosește PRIMUL rezultat non-null, deci callback-ul e mutat la începutul listei:
                // un throttle() al aplicației înregistrat înainte (ex. Limit::perMinute(300)) l-ar ocoli.
                // Pentru restul excepțiilor întoarce null.
                $exceptions->throttle(static function (Throwable $e) use ($plain): ?Lottery {
                    foreach ($plain as $class) {
                        if ($e instanceof $class) {
                            return ExceptionInspector::audit($e) === null
                                ? Lottery::odds(0, 1)->winner(static fn (): bool => false)
                                : null;
                        }
                    }

                    return null;
                });
                (function (): void {
                    /** @var \Illuminate\Foundation\Exceptions\Handler $this */
                    array_unshift($this->throttleCallbacks, array_pop($this->throttleCallbacks));
                })->call($exceptions->handler);
            }
        }

        // 3. Nivelul de log. Pe familia de wrapper-e (o singură dată, indiferent câte clase există)
        //    și pe clasele nemapate din cache.
        $levels        = AttributedHttpException::levelMap();
        $packageLevels = [];   // clasele cărora pachetul le-a dat nivelul (vezi registerLevelLazily())
        foreach ($levels as $psr => $wrapperClass) {
            $exceptions->level($wrapperClass, $psr);
            $packageLevels[$wrapperClass] = true;
        }
        // Handler::mapLogLevel() ia PRIMA potrivire instanceof → subclasele (mai adânci) se înregistrează înaintea
        // părinților, altfel un părinte ar impune nivelul lui și subclaselor care își declară propriul nivel.
        $classes = $cache->all();
        uksort($classes, static fn (string $a, string $b): int => self::depth($b) <=> self::depth($a));
        foreach ($classes as $class => $data) {
            $level = $data['log_as'] ?? self::derivedLevel($data);
            if (is_string($level) && isset($levels[$level]) && is_subclass_of($class, Throwable::class)) {
                /** @var 'debug'|'info'|'notice'|'warning'|'error'|'critical'|'alert'|'emergency' $level  validat prin isset($levels[$level]) */
                $exceptions->level($class, $level);
                $packageLevels[$class] = true;
            }
        }
        // Cache-ul poate fi gol (producție fără bootstrap/cache/errors.php și fără flag-uri active): atunci clasele
        // atribuite primesc nivelul la primul report — callback-ul pachetului rulează înainte de mapLogLevel().

        // 4. Îmbogățirea liniei de log Laravel — LogReporter e scos din default încă din 2.0.
        //    Handler::exceptionContext() NU protejează contextCallbacks: o excepție aici ar opri logarea
        //    Laravel a ORICĂREI excepții. De aceea try/catch + CriticalLog aici, nu în apelanți.
        $exceptions->context(function (Throwable $e): array {
            try {
                return [
                    'error_id'         => ErrorIdentity::for($e),
                    'error_code'       => ExceptionInspector::errorCode($e),
                    'original_message' => self::originalMessage($e),   // wrapper-ul are mesajul public
                    'error_context'    => ExceptionInspector::sanitizedContext($e),
                ];
            } catch (Throwable $failure) {
                CriticalLog::once('laravel-errors log context failed', $failure, ['for' => $e::class]);

                return [];
            }
        });

        // 5. throttle() nativ — DOAR în producție: rulează în shouldntReport() și când se declanșează
        //    nu mai rulează NICIUN reporter (nici Debugbar/Xdebug). Fail-open garantat de Laravel (rescue).
        //    Clasele cu #[Audit] NU sunt limitate aici: AuditReporter nu e niciodată rate-limitat, iar celelalte
        //    reportere ale lor rămân limitate de RateLimitedReporter.
        if (app()->isProduction() && ($config['native_throttle'] ?? true)) {
            $exceptions->throttle(function (Throwable $e) {
                $limit = ExceptionInspector::rateLimit($e);

                return $limit === null || ExceptionInspector::audit($e) !== null
                    ? null
                    : Limit::perMinutes($limit->intervalInMinutes, $limit->max)
                        ->by(RateLimitKey::for($e, $limit->by, 'laravel'));
            });
        }

        // 6. Sloturile unice, compuse.
        $exceptions->respond(fn (Response $r, Throwable $e, Request $req) => $slots->runRespond($r, $e, $req));

        if ($flags['json_decision'] ?? false) {
            $exceptions->shouldRenderJsonWhen(fn (Request $req, Throwable $e) => $slots->shouldRenderJson($req, $e));
        }

        // 7. 422 unificat (opt-in, cu Problem Details).
        if (($config['problem_details']['enabled'] ?? false) && ($config['problem_details']['unify_validation'] ?? false)) {
            $exceptions->render(fn (ValidationException $e, Request $req) => app(ValidationProblemRenderer::class)->render($e, $req));
        }

        // 8. Pipeline-ul pachetului. Contractul report(): true = Laravel loghează; false DOAR pentru #[DontReport].
        //    Cu maparea activă, callback-urile report()/render() ale aplicației tipate pe clasa originală sunt
        //    rulate de câte un pod ÎNAINTE (cele înregistrate înainte de handle()) și unul DUPĂ (restul) pipeline-ul
        //    pachetului — aceeași ordine ca fără mapare. Ancora e citită la runtime, deci referință, nu valoare.
        $mapped        = (bool) ($flags['map_http_code'] ?? false);
        $packageReport = null;
        $packageRender = null;
        $reportAnchor  = function () use (&$packageReport): mixed { return $packageReport; };
        $renderAnchor  = function () use (&$packageRender): mixed { return $packageRender; };

        if ($mapped) {
            OriginalHandlerHooks::registerReport($exceptions, $reportAnchor, before: true);
            OriginalHandlerHooks::registerRender($exceptions, $renderAnchor, before: true);
        }

        $packageReport = $exceptions->report(static function (Throwable $e) use ($exceptions, &$packageLevels): bool {
            self::registerLevelLazily($exceptions, $e, $packageLevels);

            return app(ErrorManagerInterface::class)->report($e);
        });
        $packageRender = fn (Throwable $e, Request $req) => app(ErrorManagerInterface::class)->render($e, $req);
        $exceptions->render($packageRender);

        if ($mapped) {
            OriginalHandlerHooks::registerReport($exceptions, $reportAnchor, before: false);
            OriginalHandlerHooks::registerRender($exceptions, $renderAnchor, before: false);
        }
    }

    /**
     * Mesajul excepției care descrie eroarea (subject()): un lanț netransparent (`new RuntimeException('x',
     * previous: $pdo)`) e o eroare nouă — mesajul ei, nu al cauzei (atribuite sau nu).
     */
    private static function originalMessage(Throwable $e): string
    {
        return ExceptionInspector::subject($e)->getMessage();
    }

    /**
     * map()-ul aplicației (nu al pachetului) care se potrivește excepției, oriunde ar fi în exceptionMap.
     *
     * @param array<string, true> $ours
     */
    private static function appMapperFor(Exceptions $exceptions, Throwable $e, array $ours): ?callable
    {
        foreach (self::handlerProperty($exceptions, 'exceptionMap') as $class => $mapper) {
            if (! isset($ours[$class]) && is_string($class) && is_a($e, $class) && is_callable($mapper)) {
                return $mapper;
            }
        }

        return null;
    }

    /**
     * Nivelul de log al clasei aruncate, când pasul 3 nu l-a putut înregistra (cache gol). Aceeași regulă ca pasul 3:
     * doar clasele cu atribute proprii/moștenite, inserate înaintea primei clase părinte înregistrate de pachet
     * (altfel nivelul părintelui l-ar acoperi), dar după level()-urile aplicației. Nu aruncă niciodată.
     *
     * @param array<string, true> $packageLevels
     */
    private static function registerLevelLazily(Exceptions $exceptions, Throwable $e, array &$packageLevels): void
    {
        try {
            $class = $e::class;
            if (isset($packageLevels[$class])) {
                return;
            }

            $data  = ExceptionInspector::attributes($e);
            $level = $data['log_as'] ?? self::derivedLevel($data);
            if (! in_array($level, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                return;
            }

            $packageLevels[$class] = true;
            $ours                  = $packageLevels;

            (function () use ($class, $level, $ours): void {
                /** @var \Illuminate\Foundation\Exceptions\Handler $this */
                if (array_key_exists($class, $this->levels)) {
                    return;   // aplicația i-a dat deja nivelul
                }

                $sorted   = [];
                $inserted = false;
                foreach ($this->levels as $type => $existing) {
                    if (! $inserted && isset($ours[$type]) && is_subclass_of($class, (string) $type)) {
                        $sorted[$class] = $level;
                        $inserted       = true;
                    }
                    $sorted[$type] = $existing;
                }
                if (! $inserted) {
                    $sorted[$class] = $level;
                }
                $this->levels = $sorted;
            })->call($exceptions->handler);
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors lazy log level failed', $failure, ['for' => $e::class]);
        }
    }

    /** @return array<array-key, mixed> */
    private static function handlerProperty(Exceptions $exceptions, string $property): array
    {
        return (array) (fn () => property_exists($this, $property) ? $this->{$property} : [])->call($exceptions->handler);
    }

    /** @param array<array-key, mixed> $parents */
    private static function isA(string $class, array $parents): bool
    {
        foreach ($parents as $parent) {
            if (is_string($parent) && is_a($class, $parent, true)) {
                return true;
            }
        }

        return false;
    }

    private static function depth(string $class): int
    {
        return class_exists($class) ? count(class_parents($class)) : 0;
    }

    /** @param array<string, mixed> $data */
    private static function derivedLevel(array $data): ?string
    {
        return isset($data['http_code']) ? ExceptionInspector::levelForStatus((int) $data['http_code']) : null;
    }
}
