<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/**
 * Regression: AttributeValidator returns ARRAYS; errors:cache used to read them as objects
 * ($issue->level), so any validation issue crashed the command or let errors through.
 */
describe('errors:cache', function () {
    beforeEach(function () {
        $this->fixtureDir = sys_get_temp_dir() . '/laravel-errors-cache-' . uniqid();
        $this->cacheFile  = $this->app->bootstrapPath('cache/errors.php');

        File::ensureDirectoryExists($this->fixtureDir);
        File::ensureDirectoryExists(dirname($this->cacheFile));
        File::delete($this->cacheFile);

        config()->set('errors.scan_paths', [$this->fixtureDir]);
    });

    afterEach(function () {
        File::deleteDirectory($this->fixtureDir);
        File::delete($this->cacheFile);
    });

    /** Writes and loads a fixture exception class, so the scanner can both tokenize and reflect it. */
    $fixture = function (string $dir, string $class, string $attributes): void {
        $file = "{$dir}/{$class}.php";
        file_put_contents($file, <<<PHP
            <?php
            namespace CacheCommandFixtures;
            use Isaidgitmenow\\LaravelErrors\\Attributes\\ErrorCode;
            use Isaidgitmenow\\LaravelErrors\\Attributes\\TranslatedMessage;
            {$attributes}
            class {$class} extends \\RuntimeException {}
            PHP);
        require_once $file;
    };

    it('refuses to write the cache when validation reports errors', function () use ($fixture) {
        $fixture($this->fixtureDir, 'DuplicateCodeA', "#[ErrorCode('DUPLICATED_CODE')]");
        $fixture($this->fixtureDir, 'DuplicateCodeB', "#[ErrorCode('DUPLICATED_CODE')]");

        $this->artisan('errors:cache')
            ->expectsOutputToContain('is also used by')
            ->assertFailed();

        expect(file_exists($this->cacheFile))->toBeFalse();
    });

    it('writes the cache when validation only reports warnings', function () use ($fixture) {
        $fixture($this->fixtureDir, 'MissingTranslation', "#[TranslatedMessage('missing.translation.key')]");

        $this->artisan('errors:cache')
            ->expectsOutputToContain('not found for locale')
            ->assertSuccessful();

        expect(file_exists($this->cacheFile))->toBeTrue();
    });
});
