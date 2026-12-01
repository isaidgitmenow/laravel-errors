<?php
// file: src/Support/AttributedExceptionMapper.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Exceptions\Handler;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Exceptions\AttributedHttpException;
use Isaidgitmenow\LaravelErrors\Exceptions\SuppressedAttributedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use WeakMap;

final class AttributedExceptionMapper
{
    /** @var WeakMap<Throwable, AttributedHttpException> */
    private WeakMap $wrappers;

    /** Handler-ul în care ErrorHandler::handle() a înregistrat map()-urile — sursa regulilor „nu raporta". */
    private ?Handler $handler = null;

    public function __construct(private readonly Repository $config)
    {
        $this->wrappers = new WeakMap();
    }

    /**
     * Memoizat per original: Handler::mapException() e apelat de două ori (report + render)
     * și fără memoizare dontReportDuplicates() și error_id s-ar sparge.
     */
    public function wrap(Throwable $e): Throwable
    {
        if ($e instanceof AttributedHttpException || $e instanceof \Illuminate\Contracts\Support\Responsable) {
            return $e;   // Responsable își construiește singur răspunsul; wrapper-ul l-ar ascunde
        }

        if (isset($this->wrappers[$e])) {
            return $this->wrappers[$e];
        }

        // Rulează în Handler::mapException(), ÎNAINTE de orice try al pachetului: o eroare aici (cache, mesaj tradus,
        // atribut invalid) ar înlocui excepția reală atât la report cât și la render. Eșec → excepția nemapată.
        try {
            // errors.pass_through (ValidationException, AuthenticationException, HttpException...): Laravel are propriul
            // răspuns pentru ele (câmpuri de validare, redirect la login, status + headere). Un wrapper l-ar ascunde și,
            // fără #[HttpCode], ar deveni 500. Pass-through are prioritate față de atribute: renderele și reporterii pachetului
            // le ocolesc, deci #[HttpCode] / #[ErrorCode] / #[TranslatedMessage] de pe ele sunt ignorate (errors:doctor avertizează).
            // ErrorHandler nici nu înregistrează map() pentru clasele din config; aici rămân cele adăugate la runtime.
            if (app(ErrorManagerInterface::class)->isPassThrough($e)) {
                return $e;
            }

            $status  = ExceptionInspector::httpCode($e);
            $message = MessageResolver::public($e, $status, (array) $this->config->get('errors', []));
            // Un HttpExceptionInterface propriu (nu pass-through) își păstrează headerele (Allow, X-RateLimit-*...).
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            if (($retry = ExceptionInspector::retryAfter($e)) !== null) {
                $headers['Retry-After'] = (string) $retry;
            }

            // ShouldntReport wrapper: #[DontReport] fără #[Audit], sau ce Laravel ar fi ignorat pentru original
            // (ShouldntReport, dontReport()/$internalDontReport, dontReportWhen()) — Handler-ul vede doar wrapper-ul.
            $suppress = (ExceptionInspector::shouldNotReport($e) && ExceptionInspector::audit($e) === null)
                || OriginalHandlerHooks::laravelIgnores($e, $this->handler);

            $class = $suppress
                ? SuppressedAttributedHttpException::class
                : AttributedHttpException::classForLevel(ExceptionInspector::logLevel($e));

            return $this->wrappers[$e] = new $class($status, $message, $e, $headers);
        } catch (Throwable $failure) {
            CriticalLog::once('laravel-errors exception mapping failed', $failure, ['for' => $e::class]);

            return $e;
        }
    }

    public function useHandler(Handler $handler): void
    {
        $this->handler = $handler;
    }

    public function flush(): void
    {
        $this->wrappers = new WeakMap();
    }
}
