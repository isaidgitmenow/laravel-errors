<?php
// file: src/Support/AttributeScanner.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Symfony\Component\Finder\Finder;

final class AttributeScanner
{
    public function __construct(private readonly AttributeReader $reader) {}

    /**
     * Căi absolute existente; suportă glob (src/Domain/star/Exceptions).
     *
     * @param  array<array-key, string> $patterns
     * @return list<string>
     */
    public function resolvePaths(array $patterns): array
    {
        // N-05: DDD domain path auto-detection at runtime — config/errors.php nu poate depinde de ordinea încărcării config('ddd.*').
        if (function_exists('config') && ($ddd = config('ddd.domain_path')) !== null) {
            $ddd = rtrim((string) $ddd, '/\\');
            if (! self::isAbsolute($ddd) && function_exists('base_path')) {
                $ddd = base_path($ddd);   // relativ la proiect, nu la CWD-ul procesului
            }
            $patterns[] = $ddd . '/*/Exceptions';
        }

        $paths = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern, GLOB_ONLYDIR) ?: [] as $dir) {
                $paths[] = $dir;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Amprenta căilor scanate: fiecare fișier (cale + mtime). Un max(mtime) nu se schimbă la ștergerea sau
     * redenumirea unui fișier, nici la adăugarea unuia cu mtime vechi (cp -p, arhive) — memo-ul ar rămâne stale.
     *
     * @param list<string> $paths
     */
    public function fingerprint(array $paths): string
    {
        $parts = $paths;
        foreach ($this->files($paths) as $file) {
            $parts[] = $file->getPathname() . ':' . $file->getMTime();
        }

        return md5(implode('|', $parts));
    }

    /**
     * @param  list<string> $paths
     * @return array<class-string, array<string, mixed>> doar clasele cu cel puțin un atribut al pachetului
     */
    public function scan(array $paths): array
    {
        $out           = [];
        $this->scanned = [];
        $this->failures = [];
        foreach ($this->files($paths) as $file) {
            $class = $this->classFromFile($file->getRealPath());

            if ($class === null || ! class_exists($class) || ! is_subclass_of($class, \Throwable::class)) {
                continue;
            }
            $this->scanned[] = $class;

            // N-12/P-05: Un atribut invalid pe O clasă nu trebuie să dezactiveze scanarea pentru TOATE.
            // Îl înregistrăm pentru doctor și continuăm.
            try {
                $data = $this->reader->read($class);
            } catch (\Throwable $failure) {
                $this->failures[$class] = $failure->getMessage();
                continue;
            }
            if ($data !== []) {
                $out[$class] = $data;
            }
        }
        ksort($out);

        return $out;
    }

    /** @var array<class-string, string>  clase cu atribute invalide la ultima scanare — raportate de errors:cache/doctor */
    private array $failures = [];

    /** @return array<class-string, string> */
    public function failures(): array
    {
        return $this->failures;
    }

    /** @var list<class-string>  toate clasele Throwable găsite la ultima scanare, cu sau fără atribute */
    private array $scanned = [];

    /** @return list<class-string> */
    public function scannedClasses(): array
    {
        return $this->scanned;
    }

    /**
     * @param  list<string> $paths
     * @return iterable<\SplFileInfo>
     */
    private function files(array $paths): iterable
    {
        if ($paths === []) {
            return [];
        }

        return (new Finder())->files()->in($paths)->name('*.php')->sortByName()->getIterator();
    }

    /**
     * Extrage FQCN-ul PRIMEI clase declarate (PSR-4: una per fișier) prin PhpToken — fără include, fără regex fragil.
     * Sare peste `new class {}` și `Foo::class`. Întoarce null dacă nu există nicio declarație `class`.
     */
    private function classFromFile(string $path): ?string
    {
        $tokens = \PhpToken::tokenize((string) file_get_contents($path));
        $namespace = '';
        $class = null;

        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];

            if ($t->is(T_NAMESPACE)) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($tokens[$j]->is([T_NAME_QUALIFIED, T_STRING])) {
                        $namespace = $tokens[$j]->text;
                        break;
                    }
                    if ($tokens[$j]->text === ';' || $tokens[$j]->text === '{') {
                        break;
                    }
                }
            }

            if ($t->is(T_CLASS) && ! self::precededBy($tokens, $i, [T_NEW, T_DOUBLE_COLON])) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if ($tokens[$j]->is(T_STRING)) {
                        $class = $tokens[$j]->text;
                        break;
                    }
                }
                break;
            }
        }

        if ($class === null) {
            return null;   // fără clasă, sau doar enum/interface/trait/clasă anonimă
        }

        return $namespace === '' ? $class : $namespace . '\\' . $class;
    }

    /**
     * Tokenul anterior ne-whitespace e unul din $kinds? (`new class {}` și `Foo::class`, chiar cu spații).
     *
     * @param array<int, \PhpToken> $tokens
     * @param list<int>       $kinds
     */
    private static function precededBy(array $tokens, int $i, array $kinds): bool
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($tokens[$j]->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            return $tokens[$j]->is($kinds);
        }

        return false;
    }

    /** Cale absolută pe Unix (`/x`), Windows (`C:\x`, `C:/x`) sau UNC (`\\srv`). */
    private static function isAbsolute(string $path): bool
    {
        return $path !== '' && ($path[0] === '/' || $path[0] === '\\' || (bool) preg_match('~^[A-Za-z]:[\\\\/]~', $path));
    }
}
