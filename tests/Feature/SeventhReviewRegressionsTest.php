<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Isaidgitmenow\LaravelErrors\Attributes\Audit;
use Isaidgitmenow\LaravelErrors\Attributes\RetryAfter;
use Isaidgitmenow\LaravelErrors\Audit\AuditRecord;
use Isaidgitmenow\LaravelErrors\Console\Commands\MakeDddErrorCommand;
use Isaidgitmenow\LaravelErrors\Contracts\AuditSink;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorManagerInterface;
use Isaidgitmenow\LaravelErrors\ErrorsServiceProvider;
use Isaidgitmenow\LaravelErrors\Events\ExceptionReported;
use Isaidgitmenow\LaravelErrors\Exceptions\InvalidConfigurationException;
use Isaidgitmenow\LaravelErrors\Reporters\AuditReporter;
use Isaidgitmenow\LaravelErrors\Support\AttributeValidator;
use Isaidgitmenow\LaravelErrors\Support\DataSanitizer;
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;

#[Audit(retention: '30 days', category: 'seventh')]
class SvrAuditedException extends RuntimeException {}

#[RetryAfter(30)]
class SvrRetryException extends RuntimeException {}

/** Runs the provider's boot-time validation against the current config. */
function svrValidateConfiguration(): void
{
    (fn () => $this->validateConfiguration())->call(app()->getProvider(ErrorsServiceProvider::class));
}

describe('reporter pipeline', function () {
    it('keeps running the other reporters and the event when a reporter cannot be built', function () {
        config()->set('errors.audit.enabled', true);
        config()->set('errors.audit.sink', 'nope');   // AuditSinkFactory throws while building AuditReporter
        app()->forgetInstance(ErrorManagerInterface::class);
        app()->forgetInstance(AuditReporter::class);
        Event::fake([ExceptionReported::class]);

        app(ErrorManagerInterface::class)->report(new RuntimeException('x'));

        Event::assertDispatched(ExceptionReported::class);
    });
});

describe('AuditReporter', function () {
    it('writes the audit row even when the auth guard cannot be resolved', function () {
        $sink = new class implements AuditSink {
            /** @var list<AuditRecord> */
            public array $records = [];
            public function write(AuditRecord $record): void { $this->records[] = $record; }
        };
        config()->set('auth.defaults.guard', 'missing-guard');   // auth()->check() throws

        (new AuditReporter([$sink]))->report(new SvrAuditedException('x'));

        expect($sink->records)->toHaveCount(1)
            ->and($sink->records[0]->userId)->toBeNull();
    });
});

describe('boot-time configuration validation', function () {
    it('rejects a reporter that does not implement ErrorReporterInterface', function () {
        config()->set('errors.reporters', [stdClass::class]);
        expect(fn () => svrValidateConfiguration())->toThrow(InvalidConfigurationException::class, 'must implement');
    });

    it('rejects a context whose renderer does not implement ExceptionRendererInterface', function () {
        config()->set('errors.contexts', [\Isaidgitmenow\LaravelErrors\Detectors\WebDetector::class => stdClass::class]);
        expect(fn () => svrValidateConfiguration())->toThrow(InvalidConfigurationException::class, 'must implement');
    });

    it('rejects an unknown audit sink', function () {
        config()->set('errors.audit', ['enabled' => true, 'sink' => 'nope']);
        expect(fn () => svrValidateConfiguration())->toThrow(InvalidConfigurationException::class, "sink [nope]");
    });

    it('rejects a log_channel audit sink whose channel is not defined', function () {
        config()->set('errors.audit', ['enabled' => true, 'sink' => 'log_channel', 'log_channel' => 'audit']);
        expect(fn () => svrValidateConfiguration())->toThrow(InvalidConfigurationException::class, 'logging.channels');
    });

    it('rejects an audit connection that is not defined', function () {
        config()->set('errors.audit', ['enabled' => true, 'sink' => 'database', 'connection' => 'missing']);
        expect(fn () => svrValidateConfiguration())->toThrow(InvalidConfigurationException::class, 'database.connections');
    });

    it('accepts the default configuration and a defined audit channel', function () {
        config()->set('logging.channels.audit', ['driver' => 'single', 'path' => storage_path('logs/audit.log')]);
        config()->set('errors.audit', ['enabled' => true, 'sinks' => ['database', 'log_channel'], 'log_channel' => 'audit']);

        svrValidateConfiguration();

        expect(true)->toBeTrue();
    });
});

describe('respond slot', function () {
    it('returns the rendered response even when reading the attributes fails', function () {
        config()->set('errors.error_id.header', ['not', 'a', 'string']);   // makes injectErrorId() throw
        $response = new JsonResponse(['message' => 'x'], 503);

        $result = app(HandlerSlots::class)->runRespond($response, new SvrRetryException('x'), Request::create('/'));

        expect($result)->toBe($response)
            ->and($result->getStatusCode())->toBe(503);
    });
});

describe('DataSanitizer', function () {
    it('ignores empty entries in errors.sanitize instead of redacting every key', function () {
        expect(DataSanitizer::sanitize(['order_id' => 7, 'password' => 'x'], ['', ' ', 'password']))
            ->toBe(['order_id' => 7, 'password' => '[REDACTED]']);
    });
});

describe('AttributeValidator', function () {
    it('warns when #[TranslatedMessage] points at a translation group', function () {
        app('translator')->addLines(['svr.group.a' => 'A', 'svr.group.b' => 'B'], 'en');

        $issues = (new AttributeValidator())->validate(['X' => ['translated_message' => ['key' => 'svr.group']]]);

        expect(collect($issues)->pluck('message')->implode(' '))->toContain('resolves to a group of translations');
    });
});

describe('ddd:error with an absolute ddd.domain_path', function () {
    afterEach(fn () => (new Filesystem())->deleteDirectory(base_path('svr-domain')));

    it('writes inside that path instead of appending it to base_path()', function () {
        MakeDddErrorCommand::fake();
        config()->set('ddd.domain_path', base_path('svr-domain'));
        config()->set('ddd.domain_namespace', 'Domain');

        try {
            $this->artisan('ddd:error', ['name' => 'Billing:CardDeclined'])->assertSuccessful();
        } finally {
            MakeDddErrorCommand::unfake();
        }

        expect(file_exists(base_path('svr-domain/Billing/Exceptions/CardDeclined.php')))->toBeTrue();
    });
});

describe('errors.audit.connection', function () {
    beforeEach(function () {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires the pdo_sqlite extension (enabled in CI).');
        }

        $this->dbFile = tempnam(sys_get_temp_dir(), 'le-audit');
        $this->migrations = sys_get_temp_dir() . '/le-audit-migrations-' . uniqid();
        (new Filesystem())->ensureDirectoryExists($this->migrations);
        $stubs = dirname(__DIR__, 2) . '/database/migrations';
        copy("{$stubs}/create_error_audit_log_table.php.stub", "{$this->migrations}/2026_01_01_000000_create_error_audit_log_table.php");
        copy("{$stubs}/add_retention_to_error_audit_log_table.php.stub", "{$this->migrations}/2026_01_01_000001_add_retention_to_error_audit_log_table.php");

        // Two connections to the SAME database file: the app's and a dedicated one for the audit trail.
        foreach (['svr_app', 'svr_audit'] as $name) {
            config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $this->dbFile, 'prefix' => '', 'foreign_key_constraints' => false]);
        }
        config()->set('database.default', 'svr_app');
        config()->set('errors.audit', ['enabled' => true, 'sink' => 'database', 'table' => 'svr_audit_log', 'connection' => 'svr_audit']);

        $this->artisan('migrate', ['--path' => $this->migrations, '--realpath' => true])->assertSuccessful();
    });

    afterEach(function () {
        if (! isset($this->dbFile)) {
            return;   // skipped
        }
        \Illuminate\Support\Facades\DB::purge('svr_app');
        \Illuminate\Support\Facades\DB::purge('svr_audit');
        (new Filesystem())->deleteDirectory($this->migrations);
        @unlink($this->dbFile);
    });

    /** Reports an audited exception inside an app transaction that is then rolled back; returns the rows left. */
    function svrAuditRowsAfterRollback(): int
    {
        $reporter = new AuditReporter(app(\Isaidgitmenow\LaravelErrors\Audit\AuditSinkFactory::class)->make((array) config('errors.audit')));

        \Illuminate\Support\Facades\DB::connection('svr_app')->beginTransaction();
        $reporter->report(new SvrAuditedException('x'));
        \Illuminate\Support\Facades\DB::connection('svr_app')->rollBack();

        return \Illuminate\Support\Facades\DB::connection('svr_app')->table('svr_audit_log')->count();
    }

    it('creates the audit table, with the retention column, through the configured connection', function () {
        expect(\Illuminate\Support\Facades\Schema::connection('svr_audit')->hasColumn('svr_audit_log', 'retention'))->toBeTrue();
    });

    it('keeps the audit row when the transaction in which report() ran is rolled back', function () {
        expect(svrAuditRowsAfterRollback())->toBe(1);
    });

    it('loses the row with the default connection, which is why the option exists', function () {
        config()->set('errors.audit.connection', null);

        expect(svrAuditRowsAfterRollback())->toBe(0);
    });
});
