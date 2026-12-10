<?php
// file: src/ExceptionInspector.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors;

use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\DataSanitizer;
use Isaidgitmenow\LaravelErrors\Support\Masker;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

/**
 * Citește metadatele unei excepții. Static pentru compatibilitate cu API-ul existent,
 * dar toată reflecția e delegată către AttributeCache (WP-01) și tot cache-ul per obiect
 * e WeakMap (F-01: spl_object_id se reciclează; F-29: context() era executat de 5×).
 */
final class ExceptionInspector
{
    /** @var WeakMap<Throwable, Throwable>|null */
    private static ?WeakMap $originCache  = null;
    /** @var WeakMap<Throwable, array<array-key, mixed>>|null */
    private static ?WeakMap $contextCache = null;
    /** @var WeakMap<Throwable, Throwable>|null */
    private static ?WeakMap $subjectCache = null;

    // ---------------------------------------------------------------- origin & attributes

    /**
     * Excepția „de interes": dezpachetează wrapper-ul nostru, apoi alege PRIMUL nod de sus în jos
     * care poartă atributele pachetului (excepția aruncată are prioritate asupra cauzelor ei);
     * dacă niciun nod nu are atribute, cauza-rădăcină.
     */
    public static function origin(Throwable $e): Throwable
    {
        self::$originCache ??= new WeakMap();

        if (isset(self::$originCache[$e])) {
            return self::$originCache[$e];
        }

        $current = $e instanceof AttributedHttpException ? $e->original() : $e;
        $deepest = $current;

        while ($current !== null) {
            if (self::attributes($current) !== []) {
                return self::$originCache[$e] = $current;
            }
            $deepest = $current;
            $current = $current->getPrevious();
        }

        return self::$originCache[$e] = $deepest;
    }

    /**
     * Excepția care DESCRIE eroarea aruncată (mesaj, clasă, evenimente): primul nod netransparent de sus în jos
     * dintre excepția aruncată și origin(), sau origin() dacă până la el există doar noduri transparente
     * (wrapper-ul pachetului, errors.pass_through_chain_wrappers). `new RuntimeException('Checkout failed',
     * previous: $pdo)` → RuntimeException, nu PDOException; `ViewException(previous: $cardDeclined)` → CardDeclined.
     */
    public static function subject(Throwable $e): Throwable
    {
        self::$subjectCache ??= new WeakMap();

        if (isset(self::$subjectCache[$e])) {
            return self::$subjectCache[$e];
        }

        $origin  = self::origin($e);
        $current = $e instanceof AttributedHttpException ? $e->original() : $e;

        while ($current !== null && $current !== $origin) {
            if (! self::isTransparent($current)) {
                return self::$subjectCache[$e] = $current;
            }
            $current = $current->getPrevious();
        }

        return self::$subjectCache[$e] = $origin;
    }

    /**
     * Atributele care decid TRATAREA excepției aruncate (status, mesaj, cod, nivel, #[DontReport], #[Audit],
     * #[RateLimit], #[ReportTo], #[RetryAfter]). Sunt cele ale lui origin() doar dacă între excepția aruncată
     * și origin() există numai noduri transparente (adică subject() === origin()). Un
     * `new LogicException('...', previous: $cardDeclined)` este o eroare NOUĂ: nu moștenește #[DontReport] sau
     * #[HttpCode] de la cauză. Contextul (#[WithContext]) se ia în continuare din origin().
     *
     * @return array<string, mixed>
     */
    public static function governing(Throwable $e): array
    {
        $origin = self::origin($e);

        return self::subject($e) === $origin ? self::attributes($origin) : [];
    }

    /** Wrapper-e de framework care doar transportă excepția reală (ex. ViewException din Blade). */
    public static function isTransparent(Throwable $e): bool
    {
        if ($e instanceof AttributedHttpException) {
            return true;
        }

        foreach ((array) config('errors.pass_through_chain_wrappers', [\Illuminate\View\ViewException::class]) as $wrapper) {
            if (is_string($wrapper) && $e instanceof $wrapper) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public static function attributes(Throwable $e): array
    {
        return app(AttributeCache::class)->for($e::class);
    }

    public static function hasOwnAttributes(Throwable $e): bool
    {
        return self::attributes($e) !== [];
    }

    // ---------------------------------------------------------------- derived values

    public static function httpCode(Throwable $e): int
    {
        $attrs = self::governing($e);

        if (isset($attrs['http_code'])) {
            return (int) $attrs['http_code'];
        }

        // Wrapper-ul nostru sau un HttpException real: statusul e de încredere.
        if ($e instanceof HttpExceptionInterface) {
            return $e->getStatusCode();
        }

        // F-26: getCode() ca status HTTP e o convenție a APLICAȚIEI, nu a PHP-ului.
        // Opt-in, și doar pe excepția aruncată, nu pe cauza adâncă (SDK-uri terțe pun acolo statusul upstream).
        if (config('errors.http_code_from_exception_code', false)) {
            $code = $e->getCode();
            if (is_int($code) && $code >= 400 && $code < 600) {
                return $code;
            }
        }

        return (int) config('errors.default_status', 500);
    }

    public static function hasHttpCodeAttribute(Throwable $e): bool
    {
        return isset(self::governing($e)['http_code']);
    }

    public static function shouldNotReport(Throwable $e): bool
    {
        return (bool) (self::governing($e)['dont_report'] ?? false);
    }

    public static function errorCode(Throwable $e): ?string
    {
        return self::governing($e)['error_code']['code'] ?? null;
    }

    /** @return array{code: string, type: ?string, title: ?string}|null */
    public static function errorCodeDefinition(Throwable $e): ?array
    {
        return self::governing($e)['error_code'] ?? null;
    }

    /** PSR-3. #[LogAs] explicit → derivat din status → 'error'. */
    public static function logLevel(Throwable $e): string
    {
        $attrs = self::governing($e);

        if (isset($attrs['log_as'])) {
            return $attrs['log_as'];
        }

        if (isset($attrs['http_code'])) {
            return self::levelForStatus((int) $attrs['http_code']);
        }

        return 'error';
    }

    /** Nivelul PSR-3 derivat dintr-un status HTTP — sursă unică (ExceptionInspector + ErrorHandler). */
    public static function levelForStatus(int $status): string
    {
        return match (true) {
            $status === 429 => 'notice',
            $status === 503 => 'critical',
            $status < 500   => 'warning',
            default         => 'error',
        };
    }

    public static function retryAfter(Throwable $e): ?int
    {
        return self::governing($e)['retry_after'] ?? null;
    }

    public static function rateLimit(Throwable $e): ?RateLimit
    {
        $rl = self::governing($e)['rate_limit'] ?? null;

        return $rl === null ? null : new RateLimit($rl['max'], $rl['interval'], $rl['by']);
    }

    /** @return array{retention: string, category: string}|null */
    public static function audit(Throwable $e): ?array
    {
        return self::governing($e)['audit'] ?? null;
    }

    /** @return string[]|null  null = nu e restricționat / nu are atributul */
    public static function reportToChannels(Throwable $e): ?array
    {
        $attrs    = self::governing($e);
        $channels = $attrs['report_to'] ?? null;

        if ($channels === null) {
            return null;
        }

        $envs = $attrs['report_to_environments'] ?? [];
        if ($envs !== [] && ! app()->environment($envs)) {
            return null;
        }

        return $channels;
    }

    /** F-28: trans() poate întoarce array pentru o cheie de grup. I-06: parametri din proprietăți. */
    public static function translatedMessage(Throwable $e): ?string
    {
        $origin = self::origin($e);
        $def    = self::governing($e)['translated_message'] ?? null;

        if ($def === null) {
            return null;
        }

        $replace = [];
        foreach ($def['params'] ?? [] as $placeholder => $source) {
            if (is_int($placeholder)) {
                $placeholder = $source;
            }
            $replace[$placeholder] = self::paramValue($origin, $source);
        }

        // Translator-ul aruncă TypeError pentru un parametru array/obiect ne-Stringable. Rulăm și în
        // Handler::mapException() și în renderere: un mesaj tradus eșuat nu are voie să piardă #[HttpCode]
        // (maparea ar cădea pe excepția nemapată → 500). Fără traducere, MessageResolver aplică regulile obișnuite.
        try {
            $translated = isset($def['choice'])
                ? trans_choice($def['key'], (int) self::paramValue($origin, $def['choice']), $replace)
                : trans($def['key'], $replace);
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors #[TranslatedMessage] failed', $failure, ['for' => $origin::class, 'key' => $def['key']]);

            return null;
        }

        if (! is_string($translated) || $translated === $def['key']) {
            return null;
        }

        return $translated;
    }

    /**
     * Contextul #[WithContext], cu #[Sensitive] aplicat la extragere.
     * Calculat O SINGURĂ DATĂ per obiect (F-29) — metodele #[WithContext] pot fi scumpe.
     *
     * @return array<string, mixed>
     */
    public static function context(Throwable $e): array
    {
        self::$contextCache ??= new WeakMap();

        $origin = self::origin($e);   // cheia e originalul: wrapper-ul (Handler) și originalul (hook, Sentry) → același calcul

        if (isset(self::$contextCache[$origin])) {
            return self::$contextCache[$origin];
        }

        $attrs      = self::attributes($origin);
        $masks      = $attrs['sensitive'] ?? [];                 // #[Sensitive] pe proprietăți
        $classMasks = $attrs['with_context_sensitive'] ?? [];    // #[WithContext(sensitive: ...)] pe clasă
        $ctx        = [];

        foreach ($attrs['with_context'] ?? [] as $property) {
            $found = false;
            $value = self::publicPropertyValue($origin, $property, $found);
            if ($found) {
                $mask           = $masks[$property] ?? $classMasks[$property] ?? null;
                $ctx[$property] = $mask !== null ? Masker::mask($value, $mask) : $value;
            }
        }

        foreach ($attrs['with_context_methods'] ?? [] as $method) {
            if (! method_exists($origin, $method)) {
                continue;
            }
            // O metodă #[WithContext] care aruncă (relație null, serviciu căzut) nu are voie să oprească
            // raportarea excepției reale: o logăm o dată și marcăm metoda în context.
            try {
                $result = $origin->{$method}();
            } catch (Throwable $failure) {
                CriticalLog::once('laravel-errors #[WithContext] method failed', $failure, ['for' => $origin::class, 'method' => $method]);
                $ctx['__context_failed'][] = $method;
                continue;
            }
            if (! is_array($result)) {
                continue;
            }
            // Măștile metodei au prioritate; cele de pe clasă se aplică tuturor metodelor.
            $methodMasks = ($attrs['with_context_method_sensitive'][$method] ?? []) + $classMasks;
            foreach ($result as $k => $v) {
                $ctx[$k] = isset($methodMasks[$k]) ? Masker::mask($v, $methodMasks[$k]) : $v;
            }
        }

        return self::$contextCache[$origin] = $ctx;
    }

    /**
     * Contextul trecut și prin lista globală de chei sensibile — forma care iese din pachet.
     *
     * @return array<string, mixed>
     */
    public static function sanitizedContext(Throwable $e): array
    {
        return DataSanitizer::sanitize(self::context($e), (array) config('errors.sanitize', []));
    }

    // ---------------------------------------------------------------- housekeeping

    public static function flushCache(): void
    {
        self::$originCache  = new WeakMap();
        self::$contextCache = new WeakMap();
        self::$subjectCache = new WeakMap();
        if (app()->bound(AttributeCache::class)) {
            app(AttributeCache::class)->flushRuntime();
        }
    }

    private static function paramValue(Throwable $origin, string $source): mixed
    {
        $masks = self::attributes($origin)['sensitive'] ?? [];

        if (property_exists($origin, $source)) {
            $found = false;
            $v     = self::publicPropertyValue($origin, $source, $found);
            if (! $found) {
                return '';
            }

            return isset($masks[$source]) ? Masker::mask($v, $masks[$source]) : $v;
        }

        if (method_exists($origin, $source)) {
            // Ca la #[WithContext]: o metodă-parametru care aruncă nu are voie să înlocuiască excepția reală
            // (translatedMessage() rulează și în Handler::mapException(), în afara oricărui try al pachetului).
            try {
                return $origin->{$source}();
            } catch (Throwable $failure) {
                CriticalLog::once('laravel-errors #[TranslatedMessage] parameter failed', $failure, ['for' => $origin::class, 'param' => $source]);

                return '';
            }
        }

        return '';
    }

    /**
     * Citește DOAR proprietăți publice și inițializate. #[Sensitive] e aplicat de AttributeReader
     * numai pe proprietăți publice — citirea celor private/protected ar scurge valori nemascate.
     */
    private static function publicPropertyValue(object $origin, string $property, bool &$found): mixed
    {
        $found = false;

        try {
            $refProp = new \ReflectionProperty($origin, $property);
            if (! $refProp->isPublic() || $refProp->isStatic() || ! $refProp->isInitialized($origin)) {
                return null;
            }
            $value = $refProp->getValue($origin);
        } catch (\Throwable) {
            return null;
        }

        $found = true;

        return $value;
    }
}
