<?php
// file: src/ErrorManager.php  — stare finală 2.2

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Isaidgitmenow\LaravelErrors\Contracts\BypassesRateLimiting;
use Isaidgitmenow\LaravelErrors\Contracts\ContextDetectorInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\Contracts\InteractiveContextDetector;
use Isaidgitmenow\LaravelErrors\Contracts\ReportsIgnoredExceptions;
use Isaidgitmenow\LaravelErrors\Events\ExceptionRendered;
use Isaidgitmenow\LaravelErrors\Events\ExceptionReported;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Reporters\RateLimitedReporter;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\ErrorIdentity;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ErrorManager implements ErrorManagerInterface
{
    /** @var array<class-string, class-string> */
    private array $customContexts = [];

    /** @var list<class-string<ErrorReporterInterface>> */
    private array $customReporters = [];

    /** @var array<class-string, true>  dedupe — F-18 */
    private array $dynamicPassThrough = [];

    /** @param array<string, mixed>|Repository $config  union pentru testele care fac `new ErrorManager(config: [...])` (F-21) */
    public function __construct(
        private readonly array|Repository $config = [],
        private readonly ?Dispatcher $events = null,
    ) {}

    // ------------------------------------------------------------------ report

    public function report(Throwable $e): bool
    {
        // N-04: isPassThrough() și shouldNotReport() TREBUIE să fie ÎN try — o excepție din
        // AttributeCache (cache stale, store picat, atribut invalid) ar înlocui excepția reală.
        $suppress = false;
        $ran      = [];

        try {
            if ($this->isPassThrough($e)) {
                return true;    // §4: pass_through ocolește reporterii ȘI renderele pachetului; Laravel decide singur
            }

            $suppress = ExceptionInspector::shouldNotReport($e);

            if (! $suppress) {
                // Context::push e un bonus: dacă eșuează, reporterii (în special AuditReporter) tot trebuie să ruleze.
                try {
                    $this->pushContext($e);
                } catch (Throwable $failure) {
                    CriticalLog::once('laravel-errors context push failed', $failure, ['for' => $e::class]);
                }
            }

            foreach ($this->reporters() as $reporterClass) {
                // Un reporter căzut (Slack timeout, StatsD jos) — sau unul care nu poate fi construit (sink de audit
                // invalid, dependență lipsă) — nu are voie să-i oprească pe cei de după, nici ExceptionReported / metrics.
                try {
                    $reporter = app($reporterClass);

                    if (! $reporter instanceof ErrorReporterInterface) {
                        self::ignored($reporterClass, ErrorReporterInterface::class);   // addReporter() nu trece prin validarea de la boot
                        continue;
                    }
                    if ($suppress && ! $reporter instanceof ReportsIgnoredExceptions) {
                        continue;
                    }

                    $reporter = $this->wrapWithRateLimit($reporter, $e);

                    if (! $reporter->shouldReport($e)) {
                        continue;
                    }

                    $result = $reporter->report($e);
                } catch (Throwable $failure) {
                    CriticalLog::once('laravel-errors reporter failed', $failure, ['reporter' => $reporterClass, 'for' => $e::class]);
                    continue;
                }

                $ran[] = $reporterClass;

                if ($result === false) {
                    break;
                }
            }

            $this->dispatch(new ExceptionReported(
                exception:        ExceptionInspector::subject($e),
                errorId:          ErrorIdentity::for($e),
                errorCode:        ExceptionInspector::errorCode($e),
                httpStatus:       ExceptionInspector::httpCode($e),
                logLevel:         ExceptionInspector::logLevel($e),
                sanitizedContext: ExceptionInspector::sanitizedContext($e),
                reportersRun:     $ran,
            ));
        } catch (Throwable $failure) {
            // §10.1: niciodată catch gol. Rate-limitat 1/min/mesaj ca să nu inunde log-ul.
            CriticalLog::once('laravel-errors report pipeline failed', $failure, ['for' => $e::class]);
        }

        // #[DontReport] → false: oprim și logarea Laravel și callback-urile următoare (Sentry) — asta e intenția.
        // Orice altceva → true: Laravel loghează O DATĂ, cu level() + context() din ErrorHandler.
        return ! $suppress;
    }

    // ------------------------------------------------------------------ render

    public function render(Throwable $e, Request $request): ?Response
    {
        try {
            if ($this->isPassThrough($e)) {
                return null;
            }

            [$detector, $rendererClass] = $this->matchContext($e, $request);

            if ($this->shouldYieldToIgnition($detector, $request, $e)) {
                return null;
            }

            if ($rendererClass === null) {
                return null;
            }

            $renderer = app($rendererClass);
            if (! $renderer instanceof ExceptionRendererInterface) {
                self::ignored($rendererClass, ExceptionRendererInterface::class);
                return null;
            }

            $response = $renderer->render($e, $request);

            if ($response !== null) {
                // Headerele excepției (Allow, X-RateLimit-*, Retry-After din wrapper): Laravel le aplică doar în
                // renderHttpException(), care nu mai rulează când un renderer al pachetului a construit răspunsul.
                // Cele setate deja de renderer câștigă.
                if ($e instanceof HttpExceptionInterface) {
                    foreach ($e->getHeaders() as $name => $value) {
                        if (! $response->headers->has((string) $name)) {
                            $response->headers->set((string) $name, $value);
                        }
                    }
                }
                app(HandlerSlots::class)->markRendered($response);   // runRespond() nu mai emite ExceptionRendered
                $this->dispatch(new ExceptionRendered(
                    exception: ExceptionInspector::subject($e),
                    errorId:   ErrorIdentity::for($e),
                    response:  $response,
                    renderer:  $rendererClass,
                    context:   $this->contextName($detector),
                ));
            }

            return $response;
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors render pipeline failed', $failure, ['for' => $e::class]);

            return null;
        }
    }

    // ------------------------------------------------------------------ pass-through (F-06)

    public function isPassThrough(Throwable $e): bool
    {
        $classes = array_merge((array) $this->cfg('pass_through', []), array_keys($this->dynamicPassThrough));

        // Coborâm în lanț DOAR prin noduri transparente (wrapper-ul pachetului, pass_through_chain_wrappers —
        // aceeași regulă ca governing()). Pe fiecare nod atins, pass_through are prioritate asupra atributelor
        // (ca la excepția aruncată direct); un nod cu atribute proprii sau netransparent oprește căutarea:
        // `new LogicException('x', previous: $modelNotFound)` într-un view e o eroare nouă, nu un 404.
        $current = $e;
        while ($current !== null) {
            foreach ($classes as $class) {
                if (is_string($class) && $current instanceof $class) {
                    return true;
                }
            }

            if (ExceptionInspector::hasOwnAttributes($current) || ! $this->isChainWrapper($current)) {
                return false;
            }

            $current = $current instanceof AttributedHttpException ? $current->original() : $current->getPrevious();
        }

        return false;
    }

    private function isChainWrapper(Throwable $e): bool
    {
        if ($e instanceof AttributedHttpException) {
            return true;
        }

        foreach ((array) $this->cfg('pass_through_chain_wrappers', [\Illuminate\View\ViewException::class]) as $wrapper) {
            if (is_string($wrapper) && $e instanceof $wrapper) {
                return true;
            }
        }

        return false;
    }

    /** @param class-string<Throwable> $exceptionClass */
    public function addPassThrough(string $exceptionClass): void
    {
        $this->dynamicPassThrough[$exceptionClass] = true;
    }

    /**
     * Compat: API static vechi → instanță.
     *
     * @param class-string<Throwable> $exceptionClass
     */
    public static function passThrough(string $exceptionClass): void
    {
        app(ErrorManagerInterface::class)->addPassThrough($exceptionClass);
    }

    /**
     * @param class-string<ContextDetectorInterface>   $detector
     * @param class-string<ExceptionRendererInterface> $renderer
     */
    public function addContext(string $detector, string $renderer): static
    {
        $this->customContexts[$detector] = $renderer;

        return $this;
    }

    /** @param class-string<ErrorReporterInterface> $reporter */
    public function addReporter(string $reporter): static
    {
        $this->customReporters[] = $reporter;

        return $this;
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0: ?ContextDetectorInterface, 1: ?class-string} */
    private function matchContext(Throwable $e, Request $request): array
    {
        // Înregistrările runtime (addContext) câștigă și sunt încercate primele; array_merge ar fi lăsat config-ul
        // să suprascrie renderer-ul unui detector deja listat în errors.contexts.
        foreach ($this->customContexts + (array) $this->cfg('contexts', []) as $detectorClass => $rendererClass) {
            $detector = app($detectorClass);
            if (! $detector instanceof ContextDetectorInterface) {
                self::ignored($detectorClass, ContextDetectorInterface::class);   // addContext() nu trece prin validarea de la boot
                continue;
            }
            if ($detector->detect($e, $request)) {
                return [$detector, $rendererClass];
            }
        }

        return [null, null];
    }

    // N-14: Reuse HandlerSlots::shouldRenderJson() instead of inconsistent ajax()/wantsJson()
    private function shouldYieldToIgnition(?ContextDetectorInterface $detector, Request $request, Throwable $e): bool
    {
        if (! $this->cfg('respect_debug_mode', true) || ! app()->hasDebugModeEnabled()) {
            return false;
        }

        if ($detector instanceof InteractiveContextDetector) {
            return false;
        }

        // Excepția reală: callback-urile renderJsonWhen() decid adesea după tipul ei.
        return ! app(HandlerSlots::class)->shouldRenderJson($request, $e);
    }

    private function pushContext(Throwable $e): void
    {
        // I-01/I-07: push, nu add (un request poate produce mai multe erori); vizibil, nu hidden (altfel nu ajunge nicăieri).
        Context::push('errors', [
            'error_id' => ErrorIdentity::for($e),
            'class'    => ExceptionInspector::subject($e)::class,
            'code'     => ExceptionInspector::errorCode($e),
            'context'  => ExceptionInspector::sanitizedContext($e),
        ]);
    }

    private function wrapWithRateLimit(ErrorReporterInterface $reporter, Throwable $e): ErrorReporterInterface
    {
        if ($reporter instanceof BypassesRateLimiting || ExceptionInspector::rateLimit($e) === null) {
            return $reporter;
        }

        return new RateLimitedReporter($reporter);
    }

    /** @return list<class-string> */
    private function reporters(): array
    {
        /** @var list<class-string> $configured  validat la boot (ErrorsServiceProvider::validateConfiguration) */
        $configured = array_values((array) $this->cfg('reporters', []));

        return array_merge($this->customReporters, $configured);
    }

    private function contextName(?ContextDetectorInterface $detector): string
    {
        return $detector === null ? 'web' : strtolower((string) preg_replace('/Detector$/', '', class_basename($detector)));
    }

    /** O clasă înregistrată la runtime care nu implementează contractul: ignorată, dar nu tăcut. */
    private static function ignored(string $class, string $contract): void
    {
        CriticalLog::once(
            'laravel-errors ignored a class that does not implement its contract',
            new \Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException("[{$class}] must implement {$contract}."),
        );
    }

    private function dispatch(object $event): void
    {
        try {
            ($this->events ?? app(Dispatcher::class))->dispatch($event);
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors event listener failed', $failure, ['event' => $event::class]);
        }
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        if ($this->config instanceof Repository) {
            return $this->config->get("errors.{$key}", $default);
        }

        return $this->config[$key] ?? $default;
    }
}
