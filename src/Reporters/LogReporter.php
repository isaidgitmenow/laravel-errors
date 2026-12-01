<?php
// file: src/Reporters/LogReporter.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Reporters;

use Illuminate\Support\Facades\Log;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException;
use Isaidgitmenow\LaravelErrors\Support\CriticalLog;
use Isaidgitmenow\LaravelErrors\Support\ErrorIdentity;
use Throwable;

/**
 * Rutează excepțiile cu #[ReportTo] pe canalele declarate.
 *
 * Excepțiile fără #[ReportTo] (sau cu environments care nu se potrivesc) NU sunt logate aici: Laravel le
 * loghează deja pe canalul default, îmbogățit prin context() din ErrorHandler. Altfel ar apărea de două ori.
 * Laravel păstrează și linia sa default pentru excepțiile rutate — a o opri ar cere report() === false,
 * care oprește și callback-urile înregistrate după pachet (ex. Sentry). Un canal #[ReportTo] care face parte
 * din stiva default primește deci excepția de două ori.
 */
final class LogReporter implements ErrorReporterInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(array $config = []) {}

    public function shouldReport(Throwable $e): bool
    {
        return ExceptionInspector::reportToChannels($e) !== null;
    }

    public function report(Throwable $e): bool
    {
        $level   = ExceptionInspector::logLevel($e);
        $message = ExceptionInspector::subject($e)->getMessage();
        $context = [
            'exception'     => ExceptionInspector::subject($e),     // F-25: Throwable → Monolog randează stack trace-ul (originalul, nu wrapper-ul)
            'error_id'      => ErrorIdentity::for($e),
            'error_code'    => ExceptionInspector::errorCode($e),
            'error_context' => ExceptionInspector::sanitizedContext($e),   // sub cheie proprie: nu suprascrie meta
        ];

        $channels = ExceptionInspector::reportToChannels($e);

        if ($channels === null) {
            Log::log($level, $message, $context);

            return true;
        }

        $configured = array_keys((array) config('logging.channels', []));

        foreach ($channels as $channel) {
            if (! in_array($channel, $configured, true)) {
                // F-12: LogManager ar degrada TĂCUT pe emergency logger. Semnalăm eroarea de configurare o dată pe minut —
                // excepția însăși ajunge deja pe canalul default prin Laravel, nu o mai scriem a doua oară.
                CriticalLog::once(
                    'laravel-errors #[ReportTo] misconfigured',
                    new InvalidConfigurationException("Unknown log channel [{$channel}] in #[ReportTo] on " . ExceptionInspector::subject($e)::class . '.'),
                );
                continue;
            }
            Log::channel($channel)->log($level, $message, $context);
        }

        return true;
    }
}
