<?php
// file: src/Support/AttributeCache.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException;

/**
 * Sursa unică pentru „ce clase au ce atribute".
 *
 * Producție:      bootstrap/cache/errors.php (scris de errors:cache). Lipsa lui + maparea activă = excepție la boot
 *                 pentru HTTP și procesele long-running (queue:work, horizon, schedule:work, octane...).
 *                 Comenzile de mentenanță a cache-ului (errors:cache, optimize...) primesc []; orice altă comandă
 *                 artisan (migrate, tinker, storage:link...) scanează, ca deploy-ul să nu se oprească.
 * Non-producție:  scanare la boot, memoizată în cache-ul default pe max(filemtime) al căilor scanate și al
 *                 claselor părinte (modelul DiscoverEvents din Laravel; nu scriem în bootstrap/cache automat).
 * Orice clasă necunoscută (vendor): reflecție directă prin AttributeReader, memoizată per proces.
 */
final class AttributeCache
{
    public const VERSION = '2.3.0';   // 2.3: atribute moștenite + măști per metodă

    /** @var array<class-string, array<string, mixed>>|null */
    private ?array $classes = null;

    /** @var array<string, array<string, mixed>>  memo pentru clase necunoscute (vendor) */
    private array $runtime = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly Application $app,
        private readonly AttributeReader $reader,
        private readonly AttributeScanner $scanner,
        private readonly CacheRepository $store,
        private readonly array $config,
    ) {}

    /** @return array<string, mixed> */
    public function for(string $class): array
    {
        $classes = $this->classes();

        if (isset($classes[$class])) {
            return $classes[$class];
        }

        // Un atribut invalid pe o clasă necunoscută (vendor) aruncă din newInstance(). Suntem în calea de eroare:
        // logăm o dată și continuăm fără atribute, în loc să înlocuim excepția reală cu a noastră.
        try {
            return $this->runtime[$class] ??= (class_exists($class) ? $this->reader->read($class) : []);
        } catch (\Throwable $failure) {
            CriticalLog::once("laravel-errors: invalid attribute on {$class}", $failure);

            return $this->runtime[$class] = [];
        }
    }

    /**
     * Clasele (din cache/scan, nu vendor) care au CEL PUȚIN una din cheile date.
     *
     * @return list<class-string>
     */
    public function classesWith(string ...$anyOf): array
    {
        $out = [];

        foreach ($this->classes() as $class => $data) {
            foreach ($anyOf as $key) {
                if (array_key_exists($key, $data)) {
                    $out[] = $class;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return array<class-string, array<string, mixed>> */
    public function all(): array
    {
        return $this->classes();
    }

    public function flushRuntime(): void
    {
        $this->runtime = [];
    }

    /** @return array<class-string, array<string, mixed>> */
    private function classes(): array
    {
        return $this->classes ??= $this->load();
    }

    /** @return array<class-string, array<string, mixed>> */
    private function load(): array
    {
        $file = $this->app->bootstrapPath('cache/errors.php');

        if (is_file($file)) {
            $cached = require $file;

            if (is_array($cached) && ($cached['version'] ?? null) === self::VERSION) {
                return (array) ($cached['classes'] ?? []);
            }

            $stale = true;
        }

        if ($this->app->isProduction()) {
            $flags   = (array) ($this->config['integrate_with_laravel'] ?? []);
            $command = $this->artisanCommand();

            // Comenzile care construiesc/șterg cache-ul (errors:cache, optimize, package:discover...) nu au voie să moară
            // aici — s-ar bloca exact comanda care repară lipsa fișierului. Nu au nevoie de atribute: primesc [].
            if ($command !== false && ($command === null || in_array($command, self::CACHE_MAINTENANCE_COMMANDS, true))) {
                return [];
            }

            if (in_array(true, $flags, true)) {
                // Comenzile artisan obișnuite (migrate, tinker, storage:link...) rulează înainte de `optimize` în
                // deploy și după un upgrade al pachetului: scanează, nu opresc deploy-ul.
                if ($command !== false && ! in_array($command, self::WORKER_COMMANDS, true)) {
                    return $this->scan();
                }

                // HTTP, Octane și workerii (queue:work, horizon, schedule) eșuează zgomotos.
                $why = ($stale ?? false) ? 'has an old version' : 'is missing';
                throw new InvalidConfigurationException(
                    "laravel-errors: integrate_with_laravel is enabled but bootstrap/cache/errors.php {$why}. "
                    . 'Run `php artisan errors:cache` (or `optimize`) during deploy.'
                );
            }

            return [];
        }

        return $this->scan();
    }

    /** @return array<class-string, array<string, mixed>> */
    private function scan(): array
    {
        // non-producție: scanare memoizată pe mtime; dacă store-ul e picat, scanăm nememoizat — nu murim în calea de eroare.
        // Atributele se moștenesc, deci și clasele părinte din AFARA scan_paths invalidează memo-ul (ancestors).
        $paths = $this->scanner->resolvePaths((array) ($this->config['scan_paths'] ?? []));
        $key   = 'laravel-errors:scan:' . md5(implode('|', $paths) . ':' . $this->scanner->latestMtime($paths));

        try {
            $memo = $this->store->get($key);
            if (is_array($memo) && isset($memo['classes'], $memo['ancestors']) && self::fresh((array) $memo['ancestors'])) {
                return (array) $memo['classes'];
            }
        } catch (\Throwable $failure) {
            CriticalLog::once('laravel-errors: attribute scan could not be memoized', $failure);
        }

        $classes = $this->scanner->scan($paths);

        try {
            $this->store->forever($key, ['classes' => $classes, 'ancestors' => self::ancestorMtimes($this->scanner->scannedClasses())]);
        } catch (\Throwable $failure) {
            CriticalLog::once('laravel-errors: attribute scan could not be memoized', $failure);
        }

        return $classes;
    }

    /** Comenzi care trebuie să ruleze înainte ca bootstrap/cache/errors.php să existe (deploy, composer install). */
    private const CACHE_MAINTENANCE_COMMANDS = [
        'errors:cache', 'errors:clear', 'errors:doctor',
        'optimize', 'optimize:clear', 'package:discover', 'clear-compiled',
        'config:cache', 'config:clear', 'cache:clear', 'route:cache', 'route:clear',
        'view:cache', 'view:clear', 'event:cache', 'event:clear',
        'vendor:publish', 'list', 'help', 'about', 'env', 'down', 'up',
    ];

    /** Procese long-running: servesc trafic/job-uri, deci în producție cer cache-ul, ca HTTP. */
    private const WORKER_COMMANDS = [
        'queue:work', 'queue:listen', 'horizon', 'horizon:work', 'horizon:supervisor',
        'schedule:run', 'schedule:work', 'octane:start', 'octane:frankenphp', 'octane:roadrunner',
        'octane:swoole', 'reverb:start', 'pulse:work', 'pulse:check',
    ];

    /**
     * Comanda artisan curentă: string, null pentru `php artisan` fără argument (→ list),
     * false când procesul nu e o comandă artisan (HTTP, worker Octane, PHPUnit...).
     */
    private function artisanCommand(): string|null|false
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        $script = (string) ($_SERVER['argv'][0] ?? '');
        if (basename($script) !== 'artisan') {
            return false;
        }

        return (new \Symfony\Component\Console\Input\ArgvInput())->getFirstArgument();
    }

    /**
     * @param  list<class-string> $classes
     * @return array<string, int|false>  fișierul fiecărei clase părinte (cu sursă PHP) → mtime
     */
    private static function ancestorMtimes(array $classes): array
    {
        $out = [];
        foreach ($classes as $class) {
            for ($ref = (new \ReflectionClass($class))->getParentClass(); $ref !== false; $ref = $ref->getParentClass()) {
                $file = $ref->getFileName();
                if ($file !== false) {
                    $out[$file] = @filemtime($file);
                }
            }
        }

        return $out;
    }

    /** @param array<string, int|false> $ancestors */
    private static function fresh(array $ancestors): bool
    {
        foreach ($ancestors as $file => $mtime) {
            if (@filemtime($file) !== $mtime) {
                return false;
            }
        }

        return true;
    }
}
