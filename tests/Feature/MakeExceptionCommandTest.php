<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;

beforeEach(function () {
    $this->files = new Filesystem();
    $this->cleanupPaths = [];
});

afterEach(function () {
    foreach ($this->cleanupPaths as $path) {
        if ($this->files->isDirectory($path)) {
            $this->files->deleteDirectory($path);
        } elseif ($this->files->exists($path)) {
            $this->files->delete($path);
        }
    }
});

describe('make:error', function () {
    it('creates an exception file in the default Exceptions directory', function () {
        $targetPath = app_path('Exceptions/PaymentFailed.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', ['name' => 'PaymentFailed'])
            ->assertSuccessful()
            ->expectsOutputToContain('PaymentFailed');

        expect($this->files->exists($targetPath))->toBeTrue();
        $contents = file_get_contents($targetPath);
        expect($contents)->toContain('namespace App\Exceptions;');
        expect($contents)->toContain('class PaymentFailed extends Exception');
    });

    it('creates an exception file in a nested directory', function () {
        $targetPath = app_path('Exceptions/Billing/InvoiceNotFound.php');
        $this->cleanupPaths[] = app_path('Exceptions/Billing');

        $this->artisan('make:error', ['name' => 'Billing/InvoiceNotFound'])
            ->assertSuccessful();

        expect($this->files->exists($targetPath))->toBeTrue();
        $contents = file_get_contents($targetPath);
        expect($contents)->toContain('namespace App\Exceptions\Billing;');
    });

    it('refuses to overwrite an already existing exception file', function () {
        $targetPath = app_path('Exceptions/DuplicatePayment.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put($targetPath, '<?php // existing');

        $this->artisan('make:error', ['name' => 'DuplicatePayment'])
            ->assertFailed()
            ->expectsOutputToContain('already exists');
    });

    it('adds HttpCode attribute when --http is not 500', function () {
        $targetPath = app_path('Exceptions/UnauthorizedAction.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', [
            'name'   => 'UnauthorizedAction',
            '--http' => '401',
        ])->assertSuccessful();

        $contents = file_get_contents($targetPath);
        expect($contents)->toContain('#[HttpCode(401)]');
        expect($contents)->toContain('use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;');
    });

    it('adds ReportTo attribute when --report is provided', function () {
        $targetPath = app_path('Exceptions/FraudDetected.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', [
            'name'     => 'FraudDetected',
            '--report' => 'slack',
        ])->assertSuccessful();

        $contents = file_get_contents($targetPath);
        expect($contents)->toContain("#[ReportTo('slack')]");
        expect($contents)->toContain('use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;');
    });

    it('adds ReportTo attribute with multiple channels and envs', function () {
        $targetPath = app_path('Exceptions/CriticalError.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', [
            'name'     => 'CriticalError',
            '--report' => 'slack,sentry',
            '--report-env' => 'prod,staging',
        ])->assertSuccessful();

        $contents = file_get_contents($targetPath);
        expect($contents)->toContain("#[ReportTo(['slack', 'sentry'], environments: ['prod', 'staging'])]");
    });

    it('generates a simple error archetype with --type=simple', function () {
        $targetPath = app_path('Exceptions/ActionRejected.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', [
            'name'   => 'ActionRejected',
            '--type' => 'simple',
            '--http' => '422',
        ])->assertSuccessful();

        $contents = file_get_contents($targetPath);
        expect($contents)->toContain('#[HttpCode(422)]');
        expect($contents)->toContain('#[DontReport]');
        expect($contents)->toContain('use Isaidgitmenow\LaravelErrors\Attributes\DontReport;');
    });

    it('defaults to 400 for --type=simple when --http is omitted', function () {
        $targetPath = app_path('Exceptions/SimpleClientError.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', [
            'name'   => 'SimpleClientError',
            '--type' => 'simple',
        ])->assertSuccessful();

        $contents = file_get_contents($targetPath);
        expect($contents)->toContain('#[HttpCode(400)]');
        expect($contents)->toContain('#[DontReport]');
    });

    it('generates a monitored error archetype with --type=monitored', function () {
        $targetPath = app_path('Exceptions/StripeFailed.php');
        $this->cleanupPaths[] = app_path('Exceptions');

        $this->artisan('make:error', [
            'name'     => 'StripeFailed',
            '--type'   => 'monitored',
            '--http'   => '503',
            '--report' => 'slack',
        ])->assertSuccessful();

        $contents = file_get_contents($targetPath);
        expect($contents)->toContain('#[HttpCode(503)]');
        expect($contents)->toContain("#[ReportTo('slack')]");
        expect($contents)->toContain('#[RateLimit(max: 5, intervalInMinutes: 1)]');
        expect($contents)->toContain("#[WithContext(['entityId'])]");
        expect($contents)->toContain('use Throwable;');
        expect($contents)->toContain('?Throwable $previous = null');
        expect($contents)->toContain('parent::__construct($message, previous: $previous);');
    });

    it('fails when an invalid --type option is provided', function () {
        $this->artisan('make:error', [
            'name'   => 'InvalidTypeError',
            '--type' => 'unsupported',
        ])->assertFailed()
            ->expectsOutputToContain("Invalid --type [unsupported]");
    });
});
