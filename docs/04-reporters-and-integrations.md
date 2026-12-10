# Reporters And Integrations

## 📢 Reporters

Reporters determine how errors are logged or sent to external trackers (like Sentry or Flare). The pipeline loops through these sequentially. A reporter that throws (for example a Slack webhook timing out) does not stop the pipeline: the failure is logged once per minute on the critical log and the next reporters, the `ExceptionReported` event and the `metrics` callable still run. Returning `false` from `report()` is still the way to stop the remaining reporters on purpose.

- **`LogReporter`**:
  Uses Laravel's core `Log` facade to route errors to specific channels defined by `#[ReportTo]`. In v2.0+, `LogReporter` is not in the default reporters list because Laravel's native logger is already automatically enriched via `context()` in `ErrorHandler::handle()`. Add `LogReporter` to `config('errors.reporters')` when using channel-specific routing via `#[ReportTo]`. It **only** handles exceptions with a `#[ReportTo]` whose `environments` match; everything else is left to Laravel's own log line, so nothing is logged twice. An unknown channel name is reported once per minute as a configuration error on the critical log.
- **`DebugbarReporter`**:
  Integrates with `barryvdh/laravel-debugbar`. It forces exceptions marked with `#[DontReport]` to still appear in the Debugbar's 'Exceptions' tab locally. It also dumps the sanitized `#[WithContext]` data directly into the 'Messages' tab.
- **`XdebugReporter`**:
  A silent, purely local reporter that pushes `#[WithContext]` data directly to your IDE via `xdebug_notify()`. It bypasses rate limiting, ensuring you see the payload every time you refresh during debugging.
- **`RateLimitedReporter`**:
  A dynamic proxy wrapper. The `ErrorManager` automatically wraps every reporter (except those implementing `BypassesRateLimiting`, such as `XdebugReporter`, `DebugbarReporter` and `AuditReporter`) with this class if the exception carries the `#[RateLimit]` attribute. It counts occurrences in a fixed window in your default cache store to suppress duplicate reports within the specified interval, saving API quota for Sentry/Flare. If the cache store is down, it fails open and reports.
- **`AuditReporter`**:
  Detects exceptions decorated with `#[Audit]` and dispatches them to configured `AuditSink` implementations (database or log channels). When `errors.audit.enabled` is `true`, `AuditReporter` is automatically injected into the pipeline by `ErrorsServiceProvider` without requiring manual entry in `errors.reporters`.

---

## 📊 Metrics Hook (`errors.metrics`)

Every reported exception dispatches an `ExceptionReported` event. To feed a metrics backend without writing a listener yourself, point `errors.metrics` at an invokable class (or a Closure, if you do not cache your config):

```php
// config/errors.php
'metrics' => \App\Errors\ErrorMetrics::class,
```

```php
namespace App\Errors;

use Isaidgitmenow\LaravelErrors\Events\ExceptionReported;

final class ErrorMetrics
{
    public function __invoke(ExceptionReported $event): void
    {
        // Send to your metrics backend (StatsD, Prometheus, Datadog...)
        app(MetricsClient::class)->increment('errors', [
            'code'   => $event->errorCode ?? 'none',
            'status' => $event->httpStatus,
            'level'  => $event->logLevel,
        ]);
    }
}
```

The event carries `exception`, `errorId`, `errorCode`, `httpStatus`, `logLevel`, `sanitizedContext` and `reportersRun`. If the callable throws (metrics backend down), the failure is logged once per minute and your application's own `ExceptionReported` listeners still run.

---


---

## 💬 Slack Integration Example

This package integrates perfectly with Laravel's native logging system, meaning sending errors to Slack is incredibly easy.

### 1. Configure the Webhook
Make sure you have set the webhook URL in your `.env` file. The `slack` channel is already pre-configured in Laravel's `config/logging.php`.

```env
LOG_SLACK_WEBHOOK_URL=https://hooks.slack.com/services/T00000000/B00000000/XXXXXXXXXXXXXXXXXXXXXXXX
```

### 2. Attach the Attribute
Simply add the `#[ReportTo('slack')]` attribute to any exception you want to send to Slack.

```php
namespace App\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

#[ReportTo('slack')]
class CriticalPaymentException extends Exception
{
    // ...
}
```

Add `LogReporter` to `errors.reporters` (it is not enabled by default). It then detects the attribute and routes the exception through `Log::channel('slack')->log(...)`, at the exception's log level (`error` unless `#[LogAs]` or `#[HttpCode]` says otherwise). You can even route to multiple channels simultaneously using `#[ReportTo(['slack', 'daily'])]`.

---


---

## 🦉 NightWatch Integration Example

If you are using NightWatch (or another external/internal tracking system), you can easily integrate it by creating a custom Reporter.

### 1. Create the Reporter
Create a new class that implements `Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface`.

```php
namespace App\Exceptions\Reporters;

use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Illuminate\Support\Facades\Http;
use Throwable;

class NightWatchReporter implements ErrorReporterInterface
{
    public function shouldReport(Throwable $e): bool
    {
        // Define when NightWatch should ignore the exception.
        // E.g., Don't send 404 Not Found errors to NightWatch.
        return ExceptionInspector::httpCode($e) !== 404;
    }

    public function report(Throwable $e): bool
    {
        // Extract context added via #[WithContext], masked and passed through the `sanitize` list
        $context = ExceptionInspector::sanitizedContext($e);

        // Send the error to NightWatch via their API
        Http::withToken(config('services.nightwatch.token'))
            ->post('https://api.nightwatch.io/v1/errors', [
                'message' => $e->getMessage(),
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'context' => $context, // This context is already sanitized!
            ]);

        // Return true to allow other reporters (like LogReporter) to also run
        return true;
    }
}
```

### 2. Register the Reporter
To enable your `NightWatchReporter`, add it to `errors.reporters` in `config/errors.php`, or register it in the `boot` method of your `AppServiceProvider`:

```php
namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Isaidgitmenow\LaravelErrors\Facades\LaravelErrors;
use App\Exceptions\Reporters\NightWatchReporter;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Runs before the reporters configured in errors.reporters
        LaravelErrors::addReporter(NightWatchReporter::class);
    }
}
```

Now, any exception thrown in your application will be automatically intercepted, sanitized, and sent to NightWatch!

---


---

## 💥 Flare (or Sentry) Integration

Integrating with Flare (or Sentry) is virtually zero-config because this package leverages **Laravel 11's Global Context**.

### How it works out of the box
When you decorate an exception with `#[WithContext]`, the `ErrorManager` automatically extracts that data, sanitizes it (hiding passwords/tokens), and injects it into Laravel's `Context` facade.

Because the official Flare package (`spatie/laravel-ignition` and `spatie/flare-client-php`) automatically reads from Laravel's Context, **all your custom exception data will magically appear in your Flare dashboard!**

### Example

```php
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[WithContext(['userId', 'subscriptionId'])]
class BillingFailedException extends \Exception
{
    public function __construct(
        public int $userId,
        public string $subscriptionId
    ) {
        parent::__construct("Billing attempt failed.");
    }
}
```

When this exception is sent to Flare, the `userId` and `subscriptionId` will automatically be present in the **Context** tab of the error on Flare, without writing any custom Flare reporters!

*(Note: If you use `#[DontReport]`, the exception will **not** be sent to Flare, keeping your error quota safe.)*

---


---

## 🐛 Laravel Debugbar Integration Example

If you have `barryvdh/laravel-debugbar` installed, the package automatically utilizes the `DebugbarReporter` in local development (`APP_DEBUG=true`) to make debugging incredibly fast without littering your code with `dd()`.

### 1. Context Dumping

When you use the `#[WithContext]` attribute, the `DebugbarReporter` automatically JSON-encodes those properties and dumps them directly into the **Messages** tab of the Debugbar.

```php
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[WithContext(['userId', 'payload'])]
class InvalidWebhookException extends \Exception
{
    public function __construct(
        public int $userId,
        public array $payload
    ) {
        parent::__construct("Invalid webhook payload received.");
    }
}
```

If this exception is thrown, you don't need to check your log files. Just open the Debugbar **Messages** tab, and you will see:
```text
[InvalidWebhookException] Context: {
    "userId": 42,
    "payload": {
        "event": "charge.failed",
        "amount": 500
    }
}
```

*Note: Just like standard logs, any keys in the `sanitize` configuration array will be automatically redacted (`[REDACTED]`) before appearing in the Debugbar.*

### 2. Seeing Suppressed Errors Locally

Normally, if you decorate an exception with `#[DontReport]`, it is completely ignored by all reporters (it won't go to your log files, Sentry, Flare, etc.).

However, during local development, this can be confusing because the error happens silently. The `ErrorManager` is smart enough to bypass the `DontReport` rule **specifically for the Debugbar**.

```php
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;

#[DontReport]
class UserCancelledActionException extends \Exception {}
```

If this exception occurs, your `laravel.log` stays clean, but the exception will still appear with its full stack trace in the **Exceptions** tab of the Debugbar, ensuring you never miss a silent failure while coding!

---


---

## 🐞 Xdebug IDE Enrichment

If you use Xdebug 3 for local development, you can leverage the `XdebugReporter` to push `#[WithContext]` payloads directly into your IDE's debugging UI.

### How it works

When an exception with `#[WithContext]` is thrown during a local request (`APP_DEBUG=true`), the package calls the native `xdebug_notify()` function. This sends a custom notification straight to your IDE (like PhpStorm or VS Code) containing the fully sanitized context.

Unlike logs or the Debugbar, this requires **zero browser interaction**. The moment the exception occurs, a popup or debug variable will appear in your IDE with the exact state of the failure!

### Configuration

It is enabled by default. To disable it, simply set the `enrich_xdebug` key to `false` in your published `config/errors.php` file:

```php
// config/errors.php
'enrich_xdebug' => false,
```

*(Note: The Xdebug reporter automatically bypasses rate limiting, so you won't lose notifications if you repeatedly refresh a failing page while debugging.)*

---


---

## 🔀 Routing to Different Log Channels

Sometimes you don't want all errors dumped into a single `laravel.log` file. You might want critical payment errors sent to an `emergency` file, API timeouts sent to a `daily` file, and generic errors handled normally.

Because this package perfectly bridges PHP Attributes with Laravel's core Logging system, routing errors to different channels is extremely simple.

### 1. Define your Channels in Laravel
First, ensure your channels are configured in Laravel's native `config/logging.php`:

```php
// config/logging.php
'channels' => [
    'payments' => [
        'driver' => 'single',
        'path' => storage_path('logs/payments.log'),
        'level' => 'debug',
    ],

    'webhooks' => [
        'driver' => 'daily',
        'path' => storage_path('logs/webhooks.log'),
        'days' => 14,
    ],
],
```

### 2. Route via Attribute
Use the `#[ReportTo]` attribute on your exception. You can pass a single string or an array of multiple channels.

```php
namespace App\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

// Send to a single custom channel
#[ReportTo('payments')]
class PaymentDeclinedException extends Exception {}

// Send to multiple channels simultaneously!
#[ReportTo(['webhooks', 'slack'])]
class WebhookSignatureInvalidException extends Exception {}
```

When these exceptions are thrown, the `LogReporter` routes the message (and context) to the channels you specified:
- `PaymentDeclinedException` is written to `storage/logs/payments.log`.
- `WebhookSignatureInvalidException` is written to `storage/logs/webhooks-2023-10-25.log` AND sent as a message to your Slack workspace.

Laravel still writes its own line to the default channel. Suppressing it would require the report callback to return `false`, which would also stop every reporter registered after the package (Sentry, for example). Exceptions **without** `#[ReportTo]` are not handled by `LogReporter` at all: Laravel's native logger already records them, so they are not logged twice.

> [!NOTE]
> If a `#[ReportTo]` channel is also part of your default `stack`, that channel receives the exception twice (once from `LogReporter`, once from Laravel). Route to channels outside the default stack to avoid it.

---


---

## 🌍 Environment-Specific Reporting

In a typical workflow, you want full Slack/PagerDuty alerts in **production**, but you don't want to be bombarded with notifications while developing locally or running CI against a staging branch.

The `environments` parameter on `#[ReportTo]` handles this elegantly:

```php
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

// Only fire Slack alerts in production
#[ReportTo('slack', environments: ['production'])]
class PaymentGatewayException extends \Exception {}

// Send to Slack in production AND staging, but not locally
#[ReportTo(['slack', 'pagerduty'], environments: ['production', 'staging'])]
class DatabaseReplicationLagException extends \Exception {}

// No restriction: always report (same as before)
#[ReportTo('slack')]
class AlwaysReportedException extends \Exception {}
```

### How it works

When `ExceptionInspector::reportToChannels()` is called by the `LogReporter`, it reads the `environments` list from the attribute. If the list is non-empty, it calls `app()->environment($environments)` against the current `APP_ENV`. If the environment doesn't match, it returns `null` instead of the channel list, and the `LogReporter` skips the channel routing. Laravel's own default log line is still written.

```
APP_ENV=local  → #[ReportTo('slack', environments: ['production'])] → null (not routed to Slack)
APP_ENV=production → same attribute → ['slack'] (routed to Slack)
```

### Combining with other attributes

You can freely combine environment filtering with the rest of the attribute API:

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[HttpCode(503)]
#[TranslatedMessage('errors.third_party_down')]
#[WithContext(['provider', 'attemptCount'])]
#[RateLimit(max: 3, intervalInMinutes: 5)]
#[ReportTo(['slack', 'emergency_file'], environments: ['production'])]
class ThirdPartyApiDownException extends \Exception
{
    public function __construct(
        public string $provider,
        public int $attemptCount,
        string $message = "Third-party API is unavailable."
    ) {
        parent::__construct($message);
    }
}
```

In this example:
- All environments see the 503 response and the translated message
- Rate limiting applies everywhere
- The Slack and emergency file alerts only fire in production

---


---

## 🏛️ Immutable Compliance Audit Trail (`#[Audit]`)

For high-compliance environments (e.g., financial transactions, healthcare, security events), errors cannot simply be rotated out with daily log files.

The package provides dedicated audit logging via the `#[Audit]` attribute and `AuditReporter`.

### Configuration

Enable auditing in `config/errors.php`:

```php
'audit' => [
    'enabled'     => true,
    'sink'        => 'database',     // 'database', 'log_channel' or a class implementing AuditSink
    'table'       => 'error_audit',  // used by the published migrations and the database sink
    'connection'  => env('ERRORS_AUDIT_CONNECTION'),   // null = default connection; see below
    'log_channel' => 'audit',
    'sinks'       => [],             // optional multi-sink: ['database', 'log_channel']
],
```

Publish and run the package migrations:
```bash
php artisan vendor:publish --tag="errors-migrations"
php artisan migrate
```

When `errors.audit.enabled` is `true`, the `AuditReporter` is automatically added to the reporter pipeline at boot.

#### A dedicated audit connection

The database sink writes through the default connection, like your application. When `report($e)` runs inside a transaction that is rolled back afterwards, the audit row is rolled back with it. On PostgreSQL, a transaction that has already failed rejects the insert. To keep every row, point `errors.audit.connection` at a separate connection. It can use the same database: a second connection has its own session, outside your transactions.

```php
// config/database.php
'connections' => [
    'mysql' => [/* ... */],
    'audit' => [/* same settings as 'mysql' */],
],
```

```dotenv
ERRORS_AUDIT_CONNECTION=audit
```

The published migrations create the table on that connection. Migrations published before this option existed use the default connection; add the same `getConnection()` method to them, or create the table on the audit connection yourself. An `errors.audit.connection` missing from `database.connections` throws an `InvalidConfigurationException` at boot.

### Decorating with `#[Audit]`

```php
use Isaidgitmenow\LaravelErrors\Attributes\Audit;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[Audit(retention: '7 years', category: 'billing')]
#[WithContext(['userId', 'transactionAmount'])]
class FraudDetectedException extends \Exception {}
```

When thrown, the `AuditReporter` persists an `AuditRecord` containing:
- Unique ULID `error_id`
- Exception class and message
- HTTP status, error code and log level
- Category (`billing`), retention policy string (`7 years`) and the computed `retain_until` date
- Sanitized `#[WithContext]` payload
- Authenticated user ID and request ID (the `X-Request-Id` header or the route fingerprint), when available
- `occurred_at` timestamp

A sink that fails is logged on the critical log and does not stop the other sinks.

The database sink never loses a row to data it does not control: the context is JSON-encoded with invalid UTF-8 replaced, and the text columns (the exception message, the client-supplied `X-Request-Id`, the user ID...) are made valid UTF-8 and cut to the column sizes of the published migrations (255 bytes for strings, 65 535 for `message`, 32 for `retention`).

Even if the exception is decorated with `#[DontReport]`, the `AuditReporter` (which implements `ReportsIgnoredExceptions`) still executes, guaranteeing that compliance records are never lost.

---
