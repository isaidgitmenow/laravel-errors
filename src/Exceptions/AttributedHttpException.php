<?php
// file: src/Exceptions/AttributedHttpException.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Wrapper-ul prin care o excepție atribuită devine „HTTP" pentru Laravel.
 *
 * NU extinde Symfony\HttpException: aceea e în Handler::$internalDontReport și ar opri raportarea.
 * Extinde \Exception, nu \RuntimeException: regulile aplicației pentru RuntimeException (dontReport, level(),
 * callback-uri tipate) nu au voie să lovească o excepție mapată a cărei clasă originală nu e RuntimeException.
 * Implementează doar interfața, pe care Laravel o verifică pentru status/randare.
 *
 * Mesajul primit e cel PUBLIC (MessageResolver) — Laravel nu maschează HttpExceptionInterface.
 * Originalul rămâne în lanț (previous) și accesibil prin original().
 *
 * Sub-clasele există pentru că Handler compară cu instanceof: level() se înregistrează pe ele o singură
 * dată (I-11), iar SuppressedAttributedHttpException implementează ShouldntReport (#[DontReport]).
 */
abstract class AttributedHttpException extends \Exception implements HttpExceptionInterface
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly int $statusCode,
        string $publicMessage,
        private readonly Throwable $original,
        private readonly array $headers = [],
    ) {
        parent::__construct($publicMessage, 0, $original);
    }

    public function getStatusCode(): int   { return $this->statusCode; }
    /** @return array<string, string> */
    public function getHeaders(): array    { return $this->headers; }
    public function original(): Throwable  { return $this->original; }

    /**
     * Delegare către original, ca hook-urile per-excepție ale Laravel să funcționeze după mapare.
     *
     * @return array<array-key, mixed>
     */
    public function context(): array
    {
        return method_exists($this->original, 'context') ? (array) $this->original->context() : [];
    }

    public function report(): mixed
    {
        // Handler face container->call([$e,'report']) și se oprește dacă rezultatul !== false.
        // Originalul poate declara report(SomeService $s) → îl apelăm tot prin container, nu direct.
        // Dacă originalul nu are report(), întoarcem false ca să nu oprim nimic.
        // Reflector::isCallable, nu method_exists: un report() protected/private ar face container->call() să arunce.
        if (! \Illuminate\Support\Reflector::isCallable([$this->original, 'report'])) {
            return false;
        }

        /** @var callable $report */
        $report = [$this->original, 'report'];

        return app()->call($report);
    }

    public function render(mixed $request): mixed
    {
        return method_exists($this->original, 'render') ? $this->original->render($request) : null;
    }

    /** @return class-string<self> */
    public static function classForLevel(string $psrLevel): string
    {
        return self::levelMap()[$psrLevel] ?? ErrorAttributedHttpException::class;
    }

    /** @return array<'debug'|'info'|'notice'|'warning'|'error'|'critical'|'alert'|'emergency', class-string<self>>  PSR-3 → clasă, pentru înregistrarea level() */
    public static function levelMap(): array
    {
        return [
            'debug'     => DebugAttributedHttpException::class,
            'info'      => InfoAttributedHttpException::class,
            'notice'    => NoticeAttributedHttpException::class,
            'warning'   => WarningAttributedHttpException::class,
            'error'     => ErrorAttributedHttpException::class,
            'critical'  => CriticalAttributedHttpException::class,
            'alert'     => AlertAttributedHttpException::class,
            'emergency' => EmergencyAttributedHttpException::class,
        ];
    }
}
