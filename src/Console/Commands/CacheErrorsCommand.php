<?php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Isaidgitmenow\LaravelErrors\Support\AttributeCache;
use Isaidgitmenow\LaravelErrors\Support\AttributeScanner;
use Isaidgitmenow\LaravelErrors\Support\AttributeValidator;

final class CacheErrorsCommand extends Command
{
    protected $signature = 'errors:cache';
    protected $description = 'Scan exception classes and cache attribute data for production.';

    public function handle(AttributeScanner $scanner, AttributeValidator $validator, Filesystem $files): int
    {
        $paths   = $scanner->resolvePaths((array) config('errors.scan_paths', []));
        $classes = $scanner->scan($paths);
        $file    = $this->laravel->bootstrapPath('cache/errors.php');

        if ($paths === []) {
            $this->warn('No scan paths configured in errors.scan_paths. Cache file will be empty.');
        }

        // N-11: Validate attributes BEFORE writing cache — refuse to write with errors.
        // N-12: classes whose attributes throw on instantiation are errors too: a cache without them would
        // silently render those exceptions as generic 500s in production.
        $issues = $validator->validate($classes);
        foreach ($scanner->failures() as $class => $message) {
            $issues[] = ['class' => $class, 'level' => 'error', 'message' => "Invalid attribute: {$message}"];
        }
        $errors = array_filter($issues, fn (array $issue) => $issue['level'] === 'error');

        foreach ($issues as $issue) {
            $method = $issue['level'] === 'error' ? 'error' : 'warn';
            $this->components->{$method}("[{$issue['class']}] {$issue['message']}");
        }

        if ($errors !== []) {
            $this->components->error('Attribute validation failed. Cache NOT written. Fix the errors above and retry.');
            return self::FAILURE;
        }

        $payload = var_export(['version' => AttributeCache::VERSION, 'classes' => $classes], true);

        // Atomic (fișier temporar + rename): un request/worker care face `require` în timpul deploy-ului nu are voie
        // să citească un fișier scris pe jumătate (ParseError la boot).
        try {
            $files->replace($file, '<?php return ' . $payload . ';' . PHP_EOL);
        } catch (\Throwable $failure) {
            $this->components->error("Failed to write cache file: {$file} ({$failure->getMessage()})");
            return self::FAILURE;
        }

        $this->info('Cached ' . count($classes) . ' attributed exception classes to ' . $file);

        return self::SUCCESS;
    }
}
