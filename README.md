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
- **Deep Attribute Inspection**: Safely traverses Laravel's wrapped exceptions (e.g., `QueryException`, `ViewException`) to find and apply your custom attributes on the original exception.
- **Spatie Ignition & Laravel Debugbar Ready**: Seamlessly integrates with local developer tools without breaking production flows.
- **Xdebug IDE Enrichment**: Push sanitized `#[WithContext]` payloads directly to your IDE as debug notifications.
- **RFC 9457 Problem Details**: The API Renderer automatically formats errors according to the IETF RFC 9457 standard (Problem Details for HTTP APIs).
- **ULID Error Identities**: Every error automatically generates a unique, sortable ULID (`ErrorIdentity`) that is injected into logs and the API response for exact tracing.
- **Auto-Injection into Laravel Context**: Automatically forwards `#[WithContext]` data to downstream trackers like Sentry or Flare via Laravel 11's global `Context`.
- **Deep Data Masking (`Masker`)**: Built-in redaction for sensitive keys using the `#[Sensitive]` attribute (supports `first_last`, `last4`, `email`, `hash`, and `length` masking) before they hit logs or external trackers.
- **Anti-Spam Rate Limiting**: Prevent cascading failures from exhausting your error tracker quotas using the `#[RateLimit]` attribute.
- **Octane Compatible**: Automatically flushes the reflection cache and dynamic state after every request under Swoole / RoadRunner to prevent memory leaks.
- **Dynamic Pass-Through**: Third-party packages can register exceptions to bypass the pipeline at runtime — no config edits required.
- **Critical Fallback Logging (`CriticalLog`)**: Ensures your application never runs completely blind. If all reporters fail or none are configured, it writes to a dedicated `storage/logs/errors-critical.log`.
- **Environment-Specific Reporting**: Restrict `#[ReportTo]` to specific environments (e.g., only send Slack alerts in `production`).
- **`make:error` Artisan Command**: Scaffold fully decorated exception classes in seconds with `php artisan make:error`.
- **Static Analysis Ready**: Ships with a `phpstan.neon.dist` pre-configured for [Larastan](https://github.com/larastan/larastan) level 8.
- **CI/CD Ready**: Includes a GitHub Actions workflow matrix covering PHP 8.4/8.5 × Laravel 11/12/13.

## 📦 Requirements

- PHP 8.4+
- Laravel 11.0+

## 🚀 Installation & Setup

You can install the package via composer:

```bash
composer require isaidgitmenow/laravel-errors
```

Optionally, publish the configuration file to customize the pipeline:

```bash
php artisan vendor:publish --tag="laravel-errors-config"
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
- **Client (API / Web)**: Receives a clean HTTP `400` error response:
  ```json
  {
      "message": "The requested action could not be completed.",
      "code": "HTTP_400",
      "status": 400,
      "error_id": "01JAX6M78N0B1C2D3E4F5G6H7J",
      "errors": []
  }
  ```
- **Inertia / Livewire / Filament**: Displays the notification without crashing component state.
- **Slack & Sentry**: **Completely silent** (no log noise, zero alert fatigue).

---

### 2️⃣ When you have an ERROR OBJECT and need MONITORING (Server / External / $previous)
> **Decision:** An internal failure occurred or an external service failed. A raw error object `$e` arrived from a `try/catch (\Throwable $e)`. You need to **pass that error object forward** (`$previous: $e`), attach **debug context**, mask secrets, and alert Slack/Sentry.

**1. Run the command:**
```bash
php artisan make:error OperationFailed --type=monitored --report=slack --env=production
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
#[WithContext] // Promoted constructor properties below are auto-logged and reported
class OperationFailed extends Exception
{
    public function __construct(
        // [1] CONTEXT PARAMETERS:
        //     Public properties are auto-captured by #[WithContext] and sent to logs/Slack/Sentry.
        //     Add your custom parameters here. Use #[Sensitive] to mask secrets:
        public int $entityId,
        #[Sensitive('last4')] public string $secretToken = '',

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

**3. Catch the incoming error object and pass it forward:**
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
      "code": "HTTP_500",
      "status": 500,
      "error_id": "01JAX7K89M2N3P4Q5R6S7T8U9V",
      "errors": []
  }
  ```
- **Slack, Sentry & Logs**: Receive full forensic context with `#[Sensitive]` masked and the original root-cause exception attached:
  ```json
  {
      "error_id": "01JAX7K89M2N3P4Q5R6S7T8U9V",
      "error_code": "HTTP_500",
      "original_message": "Connection timed out after 5000ms",
      "error_context": {
          "entityId": 101,
          "secretToken": "sk_live_****6789"
      }
  }
  ```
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
