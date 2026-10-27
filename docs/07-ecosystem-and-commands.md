# Ecosystem And Commands

## ⚙️ Queue Jobs Integration

Because this package orchestrates errors directly through Laravel's central Exception Handler (in `bootstrap/app.php`), **errors thrown inside Queue Jobs, Console Commands, and Scheduled Tasks are automatically supported.**

There is no extra setup required!

### Example

If you throw a decorated exception inside a Job:

```php
namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;

class ProcessVideoUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $videoId) {}

    public function handle(): void
    {
        // ... external API fails
        
        throw new VideoProcessingFailedException($this->videoId);
    }
}

#[ReportTo('slack')]
#[WithContext(['videoId'])]
#[RateLimit(max: 10, intervalInMinutes: 5)] // Stop spamming Slack if the queue is failing continuously
class VideoProcessingFailedException extends \Exception
{
    public function __construct(public int $videoId)
    {
        parent::__construct("Video encoding failed on the external provider.");
    }
}
```

When the Laravel Queue Worker encounters this exception, the package will automatically:
1. Extract the `videoId` into the log context.
2. Apply the anti-spam rate limiter.
3. Route the error directly to the `slack` channel.

---


---

## 💻 Artisan Commands Integration

Similar to Queue Jobs, exceptions thrown inside Artisan Commands (`php artisan ...`) are captured natively by the same `ErrorHandler`.

If a command fails, the exception is parsed for attributes (like `#[ReportTo]` or `#[WithContext]`) before the console terminates.

### Example

```php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

class SyncRemoteDataCommand extends Command
{
    protected $signature = 'app:sync-data {provider}';

    public function handle(): int
    {
        $provider = $this->argument('provider');

        // ... sync process fails
        throw new DataSyncFailedException($provider);
    }
}

#[ReportTo(['slack', 'emergency_file'])]
#[WithContext(['providerName'])]
class DataSyncFailedException extends \Exception
{
    public function __construct(public string $providerName)
    {
        parent::__construct("Failed to synchronize data from the external provider.");
    }
}
```

If you run `php artisan app:sync-data salesforce` and it fails, the error is immediately logged to the `slack` and `emergency_file` channels, complete with the `providerName: "salesforce"` context, and then the command exits with a failure status code.

---


---

## 🛠️ Generating Exceptions: `make:error`

Manually creating exception files and remembering which `use` imports to add is tedious. The `make:error` artisan command scaffolds a fully decorated exception class for you in seconds.

### Basic Usage

```bash
# Create a plain exception (no attributes)
php artisan make:error PaymentFailed

# Create with a custom HTTP status code
php artisan make:error PaymentFailed --http=402

# Create with HTTP code + reporting channel
php artisan make:error PaymentFailed --http=402 --report=slack

# Full: HTTP code + multi-channel + environment restriction
php artisan make:error PaymentFailed --http=402 --report=slack,emergency_file --env=production
```

The command places the generated file in `app/Exceptions/` (respecting sub-namespacing):

```bash
# Creates app/Exceptions/Payments/PaymentFailed.php
php artisan make:error Payments/PaymentFailed --http=402 --report=slack --env=production
```

### Generated Output

Running `php artisan make:error PaymentFailed --http=402 --report=slack --env=production` generates:

```php
<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

#[HttpCode(402)]
#[ReportTo('slack', environments: ['production'])]
class PaymentFailed extends Exception
{
    //
}
```

### What Throwing This Produces (Result)

```php
throw new PaymentFailed("Stripe gateway timed out");
```

- **HTTP Response**: The client receives HTTP 402 with a structured payload and unique trace ULID (`error_id`), regardless of whether the request came from API, Inertia, Livewire, or Filament.
- **Reporting**: Automatically routes the incident report and context to the `slack` channel (only in `production`).
- **Safety**: Unhandled exceptions never cause raw 500 white screens.

The command automatically:
- Adds only the `use` statements for the attributes you requested
- Correctly formats single vs. multi-channel `#[ReportTo]`
### Generating by Error Type Archetype

You can decide the error archetype directly using the `--type` option:

```bash
# 1. Simple Client Error (4xx, #[DontReport], no log noise)
php artisan make:error ActionRejected --type=simple --http=400

# 2. Monitored System Error (5xx, #[ReportTo], #[RateLimit], #[WithContext], receives error object $previous)
php artisan make:error OperationFailed --type=monitored --report=slack --env=production
```

### Options Reference

| Option | Default | Description |
|---|---|---|
| `{name}` | *(required)* | Class name. Supports `/` for sub-namespacing (e.g. `Billing/CardDeclined`) |
| `--type` | *(none)* | Error archetype: `"simple"` (adds `#[DontReport]`, defaults to 400) or `"monitored"` (adds `#[RateLimit]`, `#[WithContext]`, constructor with `$previous`) |
| `--http` | `500` | HTTP status code for `#[HttpCode]`. Defaults to 400 when `--type=simple` without explicit `--http`. |
| `--report` | *(none)* | Comma-separated channel name(s). Adds `#[ReportTo]`. Omitted if not specified. |
| `--env` | *(none)* | Comma-separated environment name(s). Adds the `environments:` argument to `#[ReportTo]`. Requires `--report`. |
| `--dont-report` | `false` | Explicitly adds the `#[DontReport]` attribute. |

### Custom Stubs

If you want to customize the generated file template, publish the stub to your application:

```bash
# Copy the stub to your app's stubs/ directory
cp vendor/isaidgitmenow/laravel-errors/stubs/error.stub stubs/error.stub
```

The command automatically detects `stubs/error.stub` in your project root and uses it instead of the package default.

---


---

## 🏗️ Domain Driven Design (DDD) Support

If your application uses a modular architecture via the [tey/laravel-ddd](https://github.com/jaspertey/laravel-ddd) package, you can generate decorated exceptions directly inside your Domain modules instead of the standard `app/Exceptions` folder.

The package provides a dedicated `ddd:error` Artisan command that understands your DDD architecture and respects your `config/ddd.php` paths.

### Basic Usage

You can use the shorthand DDD syntax (`Domain:Class`) to specify where the exception belongs:

```bash
php artisan ddd:error Invoicing:PaymentFailed
```
This will automatically create `src/Domain/Invoicing/Exceptions/PaymentFailed.php` (or wherever your `domain_path` is configured).

### Using the `--domain` Option

If you prefer, you can pass the domain as an explicit option instead of using the shorthand syntax:

```bash
php artisan ddd:error PaymentFailed --domain=Invoicing
```

### Full Attribute Support

Just like the standard `make:error` command, `ddd:error` supports all dynamic attributes to scaffold your exception in one line:

```bash
php artisan ddd:error Invoicing:PaymentFailed --http=402 --report=slack,pagerduty --env=production
```

This will generate a fully decorated domain exception:

```php
<?php

declare(strict_types=1);

namespace Domain\Invoicing\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

#[HttpCode(402)]
#[ReportTo(['slack', 'pagerduty'], environments: ['production'])]
class PaymentFailed extends Exception
{
    //
}
```

> **Note:** The `ddd:error` command requires the `tey/laravel-ddd` package to be installed in your project. If it is missing, the command will gracefully halt and prompt you to install it.

---


---

## ⚡ Caching & Optimization: `errors:cache` & `errors:clear`

To guarantee zero-overhead reflection in production, the package provides a native caching subsystem that compiles all exception metadata into `bootstrap/cache/errors.php`.

### Compiling Cache: `php artisan errors:cache`

```bash
php artisan errors:cache
```

This command:
1. Scans all directories defined in `config('errors.scan_paths')` using `PhpToken` (fast token-based discovery).
2. Runs static reflection on discovered exception classes.
3. Validates attribute combinations with `AttributeValidator` (e.g. valid HTTP codes, valid log levels, well-formed error codes).
4. Dumps an optimized PHP array to `bootstrap/cache/errors.php`.

Once cached, `AttributeCache` loads the pre-compiled file directly without scanning directories or reflecting classes at runtime.

> **Laravel Optimize Integration:** When you run `php artisan optimize`, Laravel automatically triggers `errors:cache` alongside config and route caches.

### Clearing Cache: `php artisan errors:clear`

```bash
php artisan errors:clear
```

Deletes `bootstrap/cache/errors.php`. This is also automatically invoked by `php artisan optimize:clear`.

---


---

## 🩺 System Health Diagnostics: `errors:doctor`

Before deploying to production, run `errors:doctor` to perform a comprehensive health check on your error-handling configuration and exception classes.

```bash
php artisan errors:doctor
```

It validates:
- Configuration sanity (`errors.php`)
- Existence of configured scan directories
- Registered Context Detectors & Exception Renderers
- Registered Error Reporters
- Discovers exceptions and checks for invalid attribute usages (e.g., malformed `#[ErrorCode]` format, invalid HTTP status codes)
- Attribute cache status (`bootstrap/cache/errors.php`)

If any issues are found, it outputs clear, actionable advice to resolve them before shipping.

---


---

## 📋 Exception Catalog: `errors:list`

Inspect all attributed exceptions defined across your codebase:

```bash
php artisan errors:list
```

You can filter exceptions by name or logging channel:

```bash
# Filter by class name substring:
php artisan errors:list --filter=Payment

# Filter by logging channel:
php artisan errors:list --channel=slack
```

The command renders a clear table showing:
- **Class**: Full class name of the exception
- **HTTP Code**: Status code configured via `#[HttpCode]`
- **Log Level**: PSR-3 log level via `#[LogAs]`
- **Error Code**: RFC 9457 code via `#[ErrorCode]`
- **Channels**: Log channels via `#[ReportTo]`
- **Rate Limit**: Thresholds via `#[RateLimit]`
- **Audit**: Retention and category via `#[Audit]`

---
