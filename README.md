# Laravel Errors 🚨

[![Latest Version on Packagist](https://img.shields.io/packagist/v/isaidgitmenow/laravel-errors.svg?style=flat-square)](https://packagist.org/packages/isaidgitmenow/laravel-errors)
[![Total Downloads](https://img.shields.io/packagist/dt/isaidgitmenow/laravel-errors.svg?style=flat-square)](https://packagist.org/packages/isaidgitmenow/laravel-errors)
[![Tests](https://img.shields.io/github/actions/workflow/status/isaidgitmenow/laravel-errors/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/isaidgitmenow/laravel-errors/actions/workflows/run-tests.yml)

Stop wrestling with `bootstrap/app.php` and bloated Exception classes. **Laravel Errors** completely reimagines exception handling in Laravel 11+ using **PHP 8.4 Attributes**.

Instead of writing custom `render()` and `report()` methods for every exception, or cluttering your global handler with complex `if ($e instanceof ...)` logic, you can now define how an exception behaves *declaratively*:

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;

#[HttpCode(402)]
#[ReportTo(['slack', 'sentry'])]
#[RateLimit(max: 5, intervalInMinutes: 1)]
class PaymentFailedException extends Exception
{
    // That's it! No render(), no report() methods.
}
```

### 🚀 Why adopt this package today?
- **Zero Boilerplate:** Ditch the massive `render` and `report` methods. Your exceptions become clean, SOLID-compliant data structures.
- **Context-Aware Rendering:** Throw an error anywhere. The package automatically detects if the request is from **Livewire, Filament, Inertia, an API, or Web**, and formats the response perfectly so your frontend doesn't break.
- **Save Your Error Quotas:** Native **Rate Limiting** (`#[RateLimit]`) prevents error spikes from exhausting your Sentry/Flare limits.
- **Automatic Context Injection:** Attach data via `#[WithContext]` and it flows automatically into Laravel's global `Context`, your logs, and your bug trackers.
- **Privacy Built-in:** Use `#[Sensitive]` to automatically redact passwords and API keys before they hit your logs.

```bash
composer require isaidgitmenow/laravel-errors
```

## ✨ Features

- **Declarative PHP 8 Attributes**: Configure HTTP codes, reporting rules, rate limiting, and context directly on your exception classes.
- **Plug-and-Play Frontend Integrations**: Automatically detects the context of the request (**Filament, Livewire, Inertia, API, Web**) and formats the response appropriately so your SPA or Admin panel doesn't break on a 500 error.
- **Bulletproof Resilience**: Includes a self-healing `try/catch` wrapper so an error in your error handler never causes a White Screen of Death (WSOD).
- **Deep Attribute Inspection**: Looks through framework wrappers such as Laravel's `ViewException` (configurable via `pass_through_chain_wrappers`) to find and apply your custom attributes on the original exception, while an exception you throw yourself always keeps its own treatment.
- **Spatie Ignition & Laravel Debugbar Ready**: Seamlessly integrates with local developer tools without breaking production flows.
- **Xdebug IDE Enrichment**: Push sanitized `#[WithContext]` payloads directly to your IDE as debug notifications.
- **RFC 9457 Problem Details**: The API Renderer automatically formats errors according to the IETF RFC 9457 standard (Problem Details for HTTP APIs).
- **ULID Error Identities**: Every error automatically generates a unique, sortable ULID (`ErrorIdentity`) that is injected into logs and the API response for exact tracing.
- **Auto-Injection into Laravel Context**: Automatically forwards `#[WithContext]` data to downstream trackers like Sentry or Flare via Laravel 11's global `Context`.
- **Deep Data Masking (`Masker`)**: Built-in redaction for sensitive keys using the `#[Sensitive]` attribute (supports `first_last`, `last4`, `email`, `hash`, and `length` masking) before they hit logs or external trackers.
- **Anti-Spam Rate Limiting**: Prevent cascading failures from exhausting your error tracker quotas using the `#[RateLimit]` attribute.
- **Octane Compatible**: Automatically flushes the reflection cache and dynamic state after every request under Swoole / RoadRunner to prevent memory leaks.
- **Dynamic Pass-Through**: Third-party packages can register exceptions to bypass the pipeline at runtime — no config edits required.
- **Critical Fallback Logging (`CriticalLog`)**: The package never fails silently. When its own pipeline breaks (a reporter throws, a cache store is down, a `#[ReportTo]` channel is misconfigured), it writes a `critical` line to your default log channel, rate-limited to once per minute per failure, even while the cache store used for that rate limit is down.
- **Environment-Specific Reporting**: Restrict `#[ReportTo]` to specific environments (e.g., only send Slack alerts in `production`).
- **`make:error` Artisan Command**: Scaffold fully decorated exception classes in seconds with `php artisan make:error`.
- **Static Analysis Ready**: Ships with a `phpstan.neon.dist` pre-configured for [Larastan](https://github.com/larastan/larastan) level 8.
- **CI/CD Ready**: Includes a GitHub Actions workflow matrix covering PHP 8.4/8.5 × Laravel 11/12/13.

## 📦 Requirements

- PHP 8.4+
- Laravel 11.27+ (11.x, 12.x or 13.x)

## 🚀 Installation & Setup

You can install the package via composer:

```bash
composer require isaidgitmenow/laravel-errors
```

Optionally, publish the configuration file to customize the pipeline:

```bash
php artisan vendor:publish --tag="errors-config"
```

Integration is incredibly simple. Open your `bootstrap/app.php` and register the handler:

```php
// bootstrap/app.php
use Illuminate\Foundation\Configuration\Exceptions;
use Isaidgitmenow\LaravelErrors\ErrorHandler;

return Application::configure(basePath: dirname(__DIR__))
    // ...
    ->withExceptions(function (Exceptions $exceptions) {
        // Let the package orchestrate your entire error pipeline:
        ErrorHandler::handle($exceptions);
    })->create();
```

> [!WARNING]
> Register response hooks with `LaravelErrors::respond()`, not `$exceptions->respond()`. Laravel keeps only one `respond()` callback. Called after `ErrorHandler::handle()`, `$exceptions->respond()` replaces the package's callback, so responses lose the `error_id` and `Retry-After`. See [HandlerSlots](docs/01-core-architecture-and-api.md).

> [!IMPORTANT]
> `#[ReportTo]` channel routing (Slack, dedicated log files...) is done by `LogReporter`, which is **not** enabled by default. Add it to `errors.reporters` in the published config when you use `#[ReportTo]`:
>
> ```php
> 'reporters' => [
>     \Isaidgitmenow\LaravelErrors\Reporters\LogReporter::class,
>     \Isaidgitmenow\LaravelErrors\Reporters\XdebugReporter::class,
>     \Isaidgitmenow\LaravelErrors\Reporters\DebugbarReporter::class,
> ],
> ```

> [!IMPORTANT]
> `#[ReportTo]` channel routing (Slack, dedicated log files...) is done by `LogReporter`, which is **not** enabled by default. Add it to `errors.reporters` in the published config when you use `#[ReportTo]`:
>
> ```php
> 'reporters' => [
>     \Isaidgitmenow\LaravelErrors\Reporters\LogReporter::class,
>     \Isaidgitmenow\LaravelErrors\Reporters\XdebugReporter::class,
>     \Isaidgitmenow\LaravelErrors\Reporters\DebugbarReporter::class,
> ],
> ```

> [!IMPORTANT]
> `#[ReportTo]` channel routing (Slack, dedicated log files...) is done by `LogReporter`, which is **not** enabled by default. Add it to `errors.reporters` in the published config when you use `#[ReportTo]`:
>
> ```php
> 'reporters' => [
>     \Isaidgitmenow\LaravelErrors\Reporters\LogReporter::class,
>     \Isaidgitmenow\LaravelErrors\Reporters\XdebugReporter::class,
>     \Isaidgitmenow\LaravelErrors\Reporters\DebugbarReporter::class,
> ],
> ```

---

## ⚡ Quick Start: 2 Error Archetypes

Exception handling boils down to one fundamental decision: **Is it a simple client error, or a monitored error requiring the error object?**

---

### 1️⃣ When you need a SIMPLE ERROR (Client mistake / 4xx)
> **Decision:** A client-side mistake occurred (validation failed, resource not found, forbidden action). You want to return the correct HTTP status and clean message to the client **without polluting your Slack or Sentry with false alarms**.

**1. Run the command:**
```bash
php artisan make:error ActionRejected --type=simple --http=400
```

**2. What it generates (`app/Exceptions/ActionRejected.php`):**
```php
namespace App\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

#[HttpCode(400)]
#[DontReport] // Client error: safe for client, suppressed from Sentry/Slack
class ActionRejected extends Exception
{
    public function __construct(
        // [1] Safe public message returned to the client / UI:
        string $message = 'The requested action could not be completed.',

        // [2] Add custom client-safe parameters here:
        // public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }
}
```

**3. Throw it in your Controller, Action, or Service:**
```php
throw new ActionRejected('The requested action could not be completed.');
```

**🎉 What happens automatically (Result):**
- **Client (API / Web)**: Receives a clean HTTP `400` error response (this is the default JSON shape; RFC 9457 Problem Details are opt-in via `problem_details.enabled`):
  ```json
  {
      "message": "The requested action could not be completed.",
      "errors": [],
      "code": "HTTP_400",
      "error_id": "01JAX6M78N0B1C2D3E4F5G6H7J"
  }
  ```
- **Inertia / Livewire / Filament**: Displays the notification without crashing component state.
- **Slack & Sentry**: **Completely silent** (no log noise, zero alert fatigue).

---

### 2️⃣ When you have an ERROR OBJECT and need MONITORING (Server / External / $previous)
> **Decision:** An internal failure occurred or an external service failed. A raw error object `$e` arrived from a `try/catch (\Throwable $e)`. You need to **pass that error object forward** (`$previous: $e`), attach **debug context**, mask secrets, and alert Slack/Sentry.

**1. Run the command:**
```bash
php artisan make:error OperationFailed --type=monitored --report=slack --report-env=production
```

**2. What it generates (`app/Exceptions/OperationFailed.php`):**
```php
namespace App\Exceptions;

use Exception;
use Throwable;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Attributes\Sensitive;

#[HttpCode(500)]
#[ReportTo('slack', environments: ['production'])]
#[RateLimit(max: 5, intervalInMinutes: 1)] // Prevents alert floods
#[WithContext(['entityId'])] // Only the public properties listed here are logged and reported
class OperationFailed extends Exception
{
    public function __construct(
        // [1] CONTEXT PARAMETERS:
        //     Public properties listed in #[WithContext([...])] above are sent to logs/Slack/Sentry.
        //     Add your custom parameters here, then list them in the attribute. Use #[Sensitive] to mask secrets:
        // public int $entityId,
        // #[Sensitive('last4')] public string $secretToken = '',

        // [2] SAFE PUBLIC MESSAGE:
        //     Message displayed to the client / UI response (masks internal server details):
        string $message = 'An unexpected error occurred.',

        // [3] INCOMING ERROR OBJECT ($previous):
        //     Pass the caught exception when wrapping inside catch (\Throwable $e):
        //     Usage: throw new self(message: '...', previous: $e);
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
```

**3. Fill in the context parameters.** Uncomment the parameters in `[1]` and list every property you want reported:
```php
#[WithContext(['entityId', 'secretToken'])]
class OperationFailed extends Exception
{
    public function __construct(
        public int $entityId,
        #[Sensitive('last4')] public string $secretToken = '',
        string $message = 'An unexpected error occurred.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
```

**4. Catch the incoming error object and pass it forward:**
```php
try {
    $thirdPartyService->execute();
} catch (\Throwable $e) { // <-- Raw incoming error object
    // Pass it forward via $previous so root cause and PHP stack trace are preserved:
    throw new OperationFailed(
        entityId: 101,
        secretToken: 'sk_live_abc123456789',
        previous: $e // <-- Preserves the root cause exception object
    );
}
```

**🎉 What happens automatically (Result):**
- **Client (API / Frontend)**: Receives a sanitized HTTP 500 error response with a tracking `error_id` reference (**never leaks secrets or stack traces**):
  ```json
  {
      "message": "An unexpected error occurred.",
      "errors": [],
      "code": "HTTP_500",
      "error_id": "01JAX7K89M2N3P4Q5R6S7T8U9V"
  }
  ```
- **Logs, Slack & Sentry**: The log entry carries the full exception chain, so the root cause (`Connection timed out after 5000ms`) and its stack trace are attached as the previous exception. The package adds this context, with `#[Sensitive]` values masked:
  ```json
  {
      "error_id": "01JAX7K89M2N3P4Q5R6S7T8U9V",
      "error_code": null,
      "original_message": "An unexpected error occurred.",
      "error_context": {
          "entityId": 101,
          "secretToken": "****6789"
      }
  }
  ```
  (`error_code` is set when the class has an `#[ErrorCode]`; Slack routing needs `LogReporter`, see the note under Installation.)
- **Anti-Spam**: If 500 requests fail within a minute, Slack receives at most 5 alerts per minute thanks to `#[RateLimit]`.

---

### 💡 Quick Comparison

| Decision | Command Archetype | What Client Receives | What Gets Sent to Slack / Sentry |
|---|---|---|---|
| **Simple Error** | `--type=simple` | Safe HTTP status + clean message | **Nothing** (0 log noise) |
| **Needs Error Object & Monitoring** | `--type=monitored` | Safe message + `error_id` tracking | Full context, masked secrets, `$previous` root cause, alert |

---

## 📚 Documentation

For detailed usage and advanced configuration, please refer to the specific documentation chapters:

### [Core Architecture And Api](docs/01-core-architecture-and-api.md)
- 🏗️ Core Architecture & API Reference
- 🕵️‍♂️ How Does It Know the Request Context?
- 🚀 The Complete Lifecycle: Generating, Throwing & Logging

### [Usage And Attributes](docs/02-usage-and-attributes.md)
- 📖 Usage: The Attributes API
- 💡 The Ultimate Exception Example
- 🤔 Do I Still Need `try/catch`?

### [Renderers](docs/03-renderers.md)
- 🎨 Context Detectors & Renderers
- 🌐 Web Renderer Example
- 📡 API Renderer Example
- ⚡ Livewire Renderer Example
- 🛡️ Filament Renderer Example
- ⚛️ Inertia.js Renderer Example

### [Reporters And Integrations](docs/04-reporters-and-integrations.md)
- 📢 Reporters
- 💬 Slack Integration Example
- 🦉 NightWatch Integration Example
- 💥 Flare (or Sentry) Integration
- 🐛 Laravel Debugbar Integration Example
- 🐞 Xdebug IDE Enrichment
- 🔀 Routing to Different Log Channels
- 🌍 Environment-Specific Reporting
- 🏛️ Immutable Compliance Audit Trail (`#[Audit]`)

### [Exception Handling Mechanics](docs/05-exception-handling-mechanics.md)
- 🚧 Bypassing the Pipeline: Native Laravel Exceptions
- 🚦 The "Pass Through" Exceptions (Complete List)
- 🤷‍♂️ Handling Generic (Un-decorated) Exceptions
- 📝 A Note on API Form Requests (`ValidationException`)
- 🛡️ Working with Gates & Permissions (`AuthorizationException`)
- 🌍 Translated Error Messages Example

### [Advanced Configuration And Patterns](docs/06-advanced-configuration-and-patterns.md)
- ⚙️ Advanced Configuration & Mechanics
- 🧩 Custom Detectors, Renderers, and Reporters
- 🏗️ Building a Custom Detector (Step-by-Step)
- 🛑 Anti-Spam: Error Rate Limiting (In-Depth)
- ⚡ Performance & Error Cache (Octane / Testing)
- 🤯 Exotic Use Cases & Advanced Patterns
- 🌐 Advanced API: Complying with JSON:API Specification

### [Ecosystem And Commands](docs/07-ecosystem-and-commands.md)
- ⚙️ Queue Jobs Integration
- 💻 Artisan Commands Integration
- 🛠️ Generating Exceptions: `make:error`
- 🏗️ Domain Driven Design (DDD) Support
- ⚡ Caching & Optimization: `errors:cache` & `errors:clear`
- 🩺 System Health Diagnostics: `errors:doctor`
- 📋 Exception Catalog: `errors:list`

### [Testing And Ci](docs/08-testing-and-ci.md)
- 🧪 Testing Your Application
- 🔬 Static Analysis with Larastan
- 🤖 Continuous Integration (GitHub Actions)



---
## ⬆️ Upgrading

This release fixes several behaviours that did not match the documentation. Most apps need no changes, but check the list:

- **Re-run `php artisan errors:cache` (or `optimize`) on deploy.** The cache format changed (version `2.3.0`); an old `bootstrap/cache/errors.php` is treated as stale, and production HTTP requests refuse to boot until it is rebuilt.
- **Attributes are inherited.** A subclass of an exception carrying `#[HttpCode]`, `#[DontReport]`, `#[LogAs]`, etc. now gets the same behaviour, matching how Laravel's own `map()`, `dontReport()` and `level()` already treated subclasses. The closest class wins when both declare the same attribute.
- **`LogReporter` only handles `#[ReportTo]` exceptions.** Other exceptions were logged twice (once by `LogReporter`, once by Laravel); now only Laravel logs them.
- **The package view lives in the `laravel-errors::` namespace.** Publish it with `--tag="laravel-errors-views"` (to `resources/views/vendor/laravel-errors`). A view you already customised in `resources/views/vendor/errors/error.blade.php` keeps working until you publish to the new location.
- **`inertia_mode => 'respond'` is deprecated.** It was never implemented; it now behaves like `'page'` and triggers a deprecation notice. Any other unknown mode throws at boot.
- **`errors.metrics` and `web_renderer.prefer_laravel_views` now work.** Both were accepted but ignored before.
- **`errors:doctor` and `errors:cache` fail on invalid attributes** (for example `#[HttpCode(200)]`) instead of silently skipping the class.
- **`php artisan make:error --type=monitored` generates `#[WithContext(['entityId'])]`.** `#[WithContext]` only ever reports the properties you list; the old stub suggested otherwise.
- **A reporter that throws no longer stops the others.** The failure is logged once per minute through the package's critical log, and the remaining reporters, `ExceptionReported` and `metrics` still run.
- **A `#[WithContext]` method that throws no longer stops the report.** The method is skipped and listed under `__context_failed`; reporters (including `AuditReporter`), events and Laravel's log line still run.
- **In an exception chain, the thrown exception's attributes win.** Before, the deepest attributed cause decided the status, message, error code and `#[DontReport]`. Only framework wrappers listed in `pass_through_chain_wrappers` (by default `ViewException`) pass a cause's attributes through; any other exception wrapping an attributed cause is a new error (for example a `LogicException` wrapping a `#[DontReport]` exception is reported as a 500).
- **`web_renderer.prefer_laravel_views` (default `true`) now applies from the first error.** Web errors without an `errors.{status}` app view render Laravel's `errors::{status}` page. Set it to `false` to keep the package page, which shows the public message and the error reference.
- **`#[Audit]` is never suppressed.** Not by a `#[DontReport]` parent with `integrate_with_laravel.dont_report`, and not by Laravel's native throttle with `#[RateLimit]`.
- **With `map_http_code`, your Handler hooks see your class again.** `dontReport()`, `dontReportWhen()` (Laravel 12+), `report()` and `render()` registered for an attributed class are reapplied to the original exception, on Laravel 11, 12 and 13. `level()` and `throttle()` are not; use `#[LogAs]` and `#[RateLimit]`.
- **`LaravelErrors::addContext()` overrides a detector listed in `errors.contexts`.** Before, the config entry silently won.
- **Artisan commands no longer fail in production when the attribute cache is missing.** Commands such as `migrate` scan instead; HTTP, Octane and workers still fail fast.
- **`inertia_mode => 'flash'` no longer redirects in a loop.** When the redirect would land on the failing page (compared by path and normalized query) or cannot flash, the error page is rendered instead.
- **Laravel's `errors::{status}` views get `$exception` and `$errors`.** `errors::403` (and pages published from Laravel's views) no longer crash; `$exception->getMessage()` is the public message.
- **With `map_http_code`, Laravel's own "never report" rules still apply** to attributed `ShouldntReport` exceptions and `HttpException` subclasses, and hooks registered before `ErrorHandler::handle()` run before the package's pipeline.
- **A `#[TranslatedMessage]` parameter method that throws no longer breaks reporting and rendering.** The parameter becomes an empty string and the failure is logged once.
- **`INF`/`NAN` in the context** are stored as the strings `INF`, `-INF` and `NAN`, and never cost an audit row.
- **`map_http_code` no longer wraps `pass_through` exceptions.** A `ValidationException` or `AuthenticationException` subclass with only `#[ErrorCode]` keeps Laravel's own response (422 with field errors, login redirect) instead of becoming a 500. The wrapper now extends `\Exception` instead of `\RuntimeException`.
- **`WebRenderer` uses your `errors/4xx` and `errors/5xx` pages** for statuses without a dedicated view, like Laravel does.
- **`#[Audit(retention: ...)]` is validated.** An interval Carbon cannot parse throws when the attribute is read (so `errors:cache` and `errors:doctor` fail) instead of disabling the audit at runtime.
- **Queue workers keep the `error_id` of a failed job until it is reported.** The per-job state is now flushed on `JobProcessing` and `JobProcessed`, not on `JobExceptionOccurred`.
- **The database audit sink cleans the message and request id**, so an invalid byte or a long `X-Request-Id` no longer loses the row on MySQL strict mode.
- **`errors:doctor` warns about attributes on `pass_through` classes.** `pass_through` wins over `#[HttpCode]`, `#[ErrorCode]`, `#[TranslatedMessage]` and the reporting attributes, also with `map_http_code`.
- **With `map_http_code`, a `map()` you registered for an attributed class is kept**, and the headers of `HttpExceptionInterface` exceptions (`Allow`, `X-RateLimit-*`...) reach responses built by the package renderers.
- **`#[DontReport]` holds on every path.** With `dont_report`, it also covers attributed exceptions that `map_http_code` leaves unwrapped (`Responsable`), and on Laravel 11 it is no longer bypassed by a `throttle()` registered before `ErrorHandler::handle()`.
- **Synchronous jobs keep the request's `error_id`.** Only real queue jobs flush the per-job state.
- **Filament: no stale notification after a full-page error.** The default notification is sent only for AJAX/Livewire requests.
- **Laravel's log line shows the thrown exception's message** as `original_message` when it wraps an attributed cause without being a framework wrapper.
- **Masks are UTF-8 safe.** `#[Sensitive]` masks count characters, invalid UTF-8 in the context is repaired, and the database audit sink never loses a row to a JSON encoding error.
- **A plain chained exception is described by itself, not by its root cause.** For `new RuntimeException('Checkout failed', previous: $pdoException)` the log's `original_message`, the client message (`expose_messages => 'always'` or debug mode), the `exception` of `ExceptionReported` / `ExceptionRendered` and the `class` in `Context` are the `RuntimeException`'s, so the SQL of the cause no longer reaches the client. Framework wrappers (`pass_through_chain_wrappers`) are still looked through.
- **`pass_through` follows the same chain rule.** A `pass_through` cause is honoured only behind framework wrappers (a `LogicException` wrapping a `ModelNotFoundException` inside a view is a 500, not a 404), and an attributed `pass_through` subclass is pass-through inside a view as well as when thrown directly.
- **With `map_http_code`, a `map()` you registered for a parent class wins**, whether you call it before or after `ErrorHandler::handle()`.
- **`#[LogAs]` and the levels derived from `#[HttpCode]` work without `errors:cache`.** In production without the cache file (and with every `integrate_with_laravel` flag off) the level is registered when the exception is first reported.
- **The `error_id` is added only to JSON objects.** A response whose top-level payload is a list keeps its shape and gets only the `X-Error-Id` header.
- **`errors:doctor`'s `pass_through` warning is accurate.** It lists `#[DontReport]` when `integrate_with_laravel.dont_report` is off, and `#[RateLimit]` as ignored only outside production (or everywhere when `native_throttle` is off).
- **`make:error` and `ddd:error` take `--report-env` instead of `--env`.** `--env` is the global Artisan option: Laravel read it at bootstrap, so the generator ran under that `APP_ENV` (and `.env.{env}`). Rename `--env=production` to `--report-env=production` in your scripts. `--env` together with `--report` now prints a warning.
- **Register response hooks with `LaravelErrors::respond()`.** `$exceptions->respond()` called after `ErrorHandler::handle()` replaces the package's slot. Responses then lose the `error_id` and `Retry-After`. The internal marker header (`X-Laravel-Errors-Rendered`) no longer leaks to clients in that case.
- **A `#[TranslatedMessage]` whose translation throws keeps the declared status.** An array parameter, for example, used to turn a `#[HttpCode(402)]` exception into a 500. The failure is now logged once, and the message falls back to the usual rules.
- **`errors:cache` writes `bootstrap/cache/errors.php` atomically**, so a request during deploy never reads a half-written file.
- **Outside production, deleting, renaming or copying an exception file refreshes the attribute scan.** Before, the memoized scan could keep a deleted class.
- **The generic message no longer looks up `laravel-errors::http.{status}`.** The package never shipped those translations. The lookup order is your `{fallback_message_prefix}.{status}`, then the HTTP status text.
- **The configuration is validated more strictly at boot.** Detectors, renderers and reporters in `errors.contexts` / `errors.reporters` must implement the package contracts. With `errors.audit.enabled`, every sink must be valid, and the `log_channel` sink needs its channel in `logging.channels`. Before, a wrong class was skipped silently, and audit rows for an undefined channel ended up in `laravel.log`.
- **A reporter that cannot be built no longer stops the others.** The failure is logged once; the remaining reporters, `ExceptionReported` and `metrics` still run. `AuditReporter` also keeps the row when the user or request id cannot be resolved.
- **New: `errors.audit.connection`.** The database audit sink and the published migrations can use a dedicated connection, so an audit row survives the rollback of the transaction in which the exception was reported. Migrations you published earlier keep using the default connection (see [the audit docs](docs/04-reporters-and-integrations.md)).
- **Filament notifications from the Livewire hook stay on panel pages.** A Livewire component outside your Filament panel no longer flashes a notification that shows up on the next page (Filament 3 always has a current panel).

---
## 🧪 Testing

The package includes a comprehensive test suite (built with Pest and Orchestra Testbench).

```bash
composer test
```

Run static analysis with Larastan:

```bash
composer phpstan
```


---
## 📜 License

The MIT License (MIT). Please see [License File](LICENSE) for more information.

---
