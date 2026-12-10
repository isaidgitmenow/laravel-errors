# Core Architecture And Api

## 🏗️ Core Architecture & API Reference

The package comprises a set of decoupled, SOLID-compliant classes to manage the lifecycle of an exception. Here is a 100% documentation coverage of the package's classes, functions, and interactions.

### 1. The Bootstrapper: `ErrorHandler`

This is the public facade used in `bootstrap/app.php`.

- **`ErrorHandler::handle(Exceptions $exceptions): void`**
  Hooks into Laravel's default exception handler. It enriches Laravel's native log line via `context()` with `error_id`, `error_code`, `original_message`, and `error_context`, maps status codes and log levels, sets up production rate limiting via `throttle()`, wires up `HandlerSlots`, and routes rendering and reporting through the `ErrorManager` pipeline.

### 2. The Orchestrator: `ErrorManager`

The `ErrorManager` is a singleton bound to the service container. It runs the entire reporting and rendering pipeline.

- **`report(Throwable $e): bool`**
  1. Checks if the exception is in `pass_through` (returns `true` to let Laravel handle it).
  2. Checks if the exception should be ignored via `#[DontReport]`.
  3. Pushes sanitized error data into Laravel's global `Context::push('errors', ...)`.
  4. Iterates over registered reporters (e.g., `AuditReporter`, `DebugbarReporter`, `XdebugReporter`).
  5. Automatically wraps reporters with `RateLimitedReporter` if the `#[RateLimit]` attribute is present.
  6. Dispatches the `ExceptionReported` event.
  7. Returns `false` if suppressed by `#[DontReport]`, or `true` to allow Laravel's native logging to proceed once.
- **`render(Throwable $e, Request $request): ?Response`**
  1. Allows `pass_through` exceptions (like `ValidationException`) to fall back to Laravel (returns `null`).
  2. Iterates through the ordered list of Context Detectors to find the first match.
  3. Intelligently yields to **Ignition** in local debug mode — but only for non-interactive contexts that do not expect JSON. Detectors that implement the `InteractiveContextDetector` marker interface (`LivewireDetector`, `InertiaDetector`, `FilamentDetector`) always keep control so partial renders are not broken, and JSON requests always get the package's JSON response.
  4. Executes the matched Renderer to produce the HTTP response (or returns `null` to let Laravel handle it).
- **`addContext(string $detector, string $renderer): static`**
  Allows third-party packages to dynamically prepend custom Detector/Renderer pairs to the pipeline. Registering a detector that is already listed in `errors.contexts` replaces its renderer: runtime registrations always win.
- **`addReporter(string $reporter): static`**
  Allows third-party packages to dynamically prepend custom Reporters to the pipeline.
- **`isPassThrough(Throwable $e): bool`**
  Checks whether the given exception instance or its class is marked for pass-through.
- **`addPassThrough(string $exceptionClass): void`**
  Dynamically registers an exception class to bypass the pipeline entirely on this manager instance.
- **`passThrough(string $exceptionClass): void`** *(static)*
  Static proxy forwarding to container-bound `addPassThrough()`. Designed for use by third-party package service providers so their internal exceptions are never captured by your error handler. See [Dynamic Pass-Through](05-exception-handling-mechanics.md#dynamic-pass-through-at-runtime) for details.

### 3. The Inspector: `ExceptionInspector`

The `ExceptionInspector` utilizes PHP Reflection via `AttributeCache` to recursively traverse the exception chain (bypassing wrappers) and extract custom attributes. Results are memoized with `WeakMap` per-request for high performance.

- **`origin(Throwable $e): Throwable`**
  Walks the chain from the thrown exception down (unwrapping the package's own HTTP wrapper) and returns the **first** exception that carries the package's attributes; if none does, the root cause. The thrown exception's attributes therefore win over those of its causes. `origin()` is where the context (`#[WithContext]`) is read from.
- **`governing(Throwable $e): array`**
  The attributes that decide how the thrown exception is **treated** (status, message, error code, log level, `#[DontReport]`, `#[Audit]`, `#[RateLimit]`, `#[ReportTo]`, `#[RetryAfter]`). They are `origin()`'s attributes only when every exception between the thrown one and `origin()` is a transparent wrapper: the package's own HTTP wrapper or a class in `errors.pass_through_chain_wrappers` (by default `ViewException`). Otherwise they are empty: `new LogicException('...', previous: $cardDeclined)` is a new error and does not inherit `#[DontReport]` or `#[HttpCode]` from its cause. All the getters below read these attributes.
- **`attributes(Throwable $e): array`**
  Returns all parsed attributes for the given exception class.
- **`httpCode(Throwable $e): int`**
  Returns the HTTP status defined by `#[HttpCode]`, or falls back to `HttpExceptionInterface::getStatusCode()`, `$e->getCode()` (if opt-in enabled), or `config('errors.default_status', 500)`.
- **`shouldNotReport(Throwable $e): bool`**
  Returns `true` if the exception is decorated with `#[DontReport]`.
- **`reportToChannels(Throwable $e): ?array`**
  Returns the specific log channels defined by `#[ReportTo]`. Returns `null` if the attribute has an `environments` restriction and the current environment does not match, so `LogReporter` skips its channel routing (Laravel's own log line is still written).
- **`translatedMessage(Throwable $e): ?string`**
  Retrieves and translates the key defined by `#[TranslatedMessage]`, interpolating any declared parameters.
- **`context(Throwable $e): array`**
  Extracts the public properties listed in `#[WithContext([...])]` and the arrays returned by `#[WithContext]` methods, with `#[Sensitive]` and `sensitive:` masks applied. A `#[WithContext]` method that throws is skipped, logged once through the package's critical log, and listed under the `__context_failed` key; the rest of the context and the report still go through.
- **`sanitizedContext(Throwable $e): array`**
  `context()` additionally passed through `DataSanitizer`, which redacts every key matching the `errors.sanitize` list. This is the form that leaves the package (logs, Context, Sentry, audit).
- **`audit(Throwable $e): ?array`**
  Returns the audit configuration (retention, category) defined by `#[Audit]`.
- **`errorCode(Throwable $e): ?string`**
  Returns the custom error code string defined by `#[ErrorCode]` (e.g. `INSUFFICIENT_FUNDS`).
- **`errorCodeDefinition(Throwable $e): ?array`**
  Returns the full `ErrorCode` definition array (`code`, `type`, `title`).
- **`logLevel(Throwable $e): string`**
  Returns the custom PSR-3 log level defined by `#[LogAs]`, or derived from HTTP status, or `'error'`.
- **`rateLimit(Throwable $e): ?RateLimit`**
  Returns the `RateLimit` attribute instance if present.
- **`retryAfter(Throwable $e): ?int`**
  Returns the retry delay in seconds defined by `#[RetryAfter]`.
- **`flushCache(): void`**
  Clears the static reflection cache. Useful during tests.

### 4. Support Tools

- **`ErrorIdentity`**
  Generates and retrieves a unique, lexicographically sortable ULID for each exception instance. This `error_id` is automatically attached to logs and returned in API responses to allow exact tracing.
- **`CriticalLog`**
  The package's own failure log. When something inside the package fails (a reporter throws, a cache store is down, an invalid attribute is found at runtime), it writes a `critical` line to the default log channel, rate-limited to once per minute per failure, and never throws itself. The rate limit uses your cache store; when that store is down, it falls back to an in-process limit, so the failure is still logged. Failures of the package are never silently swallowed.
- **`HandlerSlots`**
  A container singleton holding the two callback slots you can register: `LaravelErrors::respond()` (adjust the final response) and `LaravelErrors::renderJsonWhen()` (decide whether a request gets JSON). Replaces static callback closures to ensure testing isolation and container compatibility.

  > **Use `LaravelErrors::respond()` / `LaravelErrors::renderJsonWhen()`, not `$exceptions->respond()` / `$exceptions->shouldRenderJsonWhen()`.** Laravel keeps a single callback for each of these: `ErrorHandler::handle()` takes the respond slot (and the JSON slot when `integrate_with_laravel.json_decision` is on), and a call registered on `$exceptions` **after** it silently replaces the package's slot. The responses still render, but the `X-Error-Id` header and the `error_id` payload key, the `Retry-After` header for `#[RetryAfter]`, the `ExceptionRendered` event for responses Laravel rendered, and your own `LaravelErrors::respond()` callbacks are all lost. A call registered **before** `handle()` is the one that gets replaced. This includes the `respond()` hook that the Inertia docs suggest for error pages:
  >
  > ```php
  > ->withExceptions(function (Exceptions $exceptions) {
  >     ErrorHandler::handle($exceptions);
  >
  >     LaravelErrors::respond(function (Response $response, Throwable $e, Request $request) {
  >         // ... instead of $exceptions->respond(...)
  >     });
  > })
  > ```
- **`Masker`**
  Masks a single value with one of the `#[Sensitive]` masks (`full`, `first_last`, `last4`, `email`, `hash`, `length`).
- **`DataSanitizer`**
  Recursively walks context data and replaces the value of every key matching the `errors.sanitize` list (case-insensitive substring match) with `[REDACTED]`, before it is written to logs or injected into the Laravel Context.

---


---

## 🕵️‍♂️ How Does It Know the Request Context?

You might be wondering: *"When an exception is thrown, how does the package know whether to return an Inertia modal, a Filament toast, or a standard JSON response?"*

The package uses a pipeline of **Context Detectors** configured in `config/errors.php`. When an exception hits the `ErrorManager`, it passes the current HTTP `Request` through these detectors from top to bottom. The first one that returns `true` wins!

Here is how the default detectors work (in priority order):

1. **`ApiDetector`**: Matches requests where `$request->expectsJson()` is true, paths under one of the `api_prefixes` (default `api`), or whatever your `LaravelErrors::renderJsonWhen()` callbacks decide.
2. **`LivewireDetector`**: Checks if the request contains the `X-Livewire` header.
3. **`FilamentDetector`**: Safely checks that a Filament panel is active (`\Filament\Facades\Filament::getCurrentPanel() !== null`) and that the request path is inside that panel's path.
4. **`InertiaDetector`**: Checks if the request contains the `X-Inertia` header.
5. **`WebDetector`**: The ultimate fallback. Always returns `true` and defers rendering back to standard Laravel Blade views.

Because this detection is dynamic and based entirely on the HTTP Request, headers, and running facades, **you can throw the exact same exception class from a background Job, an API Controller, or a Filament Action**, and the package will perfectly adapt the visual response to the user's environment!

---


---

## 🚀 The Complete Lifecycle: Generating, Throwing & Logging

If you are new to the package, here is a step-by-step walkthrough of exactly how to generate an exception, throw it in your code, and see how it gets logged.

### 1. Generating the Exception
First, create your custom exception class. You can use Laravel's artisan command to create the base file:

```bash
php artisan make:exception OrderFailedException
```

### 2. Decorating with Attributes
Open the generated file in `app/Exceptions/OrderFailedException.php` and add your desired attributes.

We will add a specific HTTP Code, a translated user message, inject context, and route it directly to the `slack` channel.

```php
namespace App\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[HttpCode(422)]
#[TranslatedMessage('orders.insufficient_inventory')]
#[ReportTo('slack')]
#[WithContext(['orderId', 'failedItemSku'])] // Extracts these public properties
class OrderFailedException extends Exception
{
    // The public properties defined here will be extracted by #[WithContext]
    public function __construct(
        public int $orderId,
        public string $failedItemSku,
        string $internalDeveloperMessage = "Order processing failed due to inventory mismatch."
    ) {
        // The internal message is what gets logged (not shown to the user)
        parent::__construct($internalDeveloperMessage);
    }
}
```

### 3. Throwing the Exception
Now, you simply `throw` this exception anywhere in your application logic (Controllers, Services, Jobs, etc.).

```php
namespace App\Services;

use App\Exceptions\OrderFailedException;
use App\Models\Order;

class OrderProcessingService
{
    public function process(Order $order)
    {
        $inventoryAvailable = false; // Simulated logic

        if (! $inventoryAvailable) {
            // Throw the custom exception and pass the necessary context data
            throw new OrderFailedException(
                orderId: $order->id,
                failedItemSku: 'SKU-999'
            );
        }

        // ... continue processing
    }
}
```

### 4. What Happens Behind the Scenes?
The moment you run `throw new OrderFailedException(...)`:

1. **The Application Stops**: The standard execution stops and Laravel hands the exception over to the `ErrorHandler` in `bootstrap/app.php` (which is powered by this package).
2. **Context Extraction**: The package reads `#[WithContext]`, takes `$orderId` and `$failedItemSku`, and dynamically injects them into Laravel's Global Context (and sanitizes them if needed).
3. **The Reporters Run**:
   - Laravel writes its normal log line, enriched with `error_id`, `error_code`, `original_message` and the sanitized `error_context`.
   - With `LogReporter` enabled in `errors.reporters`, the package reads `#[ReportTo('slack')]` and fires `Log::channel('slack')->log('warning', "Order processing failed due to inventory mismatch.", [...])`. The level is `warning` because a 4xx `#[HttpCode]` maps to `warning`; use `#[LogAs]` to choose another one.
   - The developer gets a Slack notification immediately!
4. **The Renderers Run**:
   - If the request came from an **API**, it returns a `422` JSON response with the translated message.
   - If it came from a **Livewire** action, the browser receives a `laravel-errors:error` event with the translated message; inside a **Filament** panel a native red notification is also shown.
   - If it came from a **Queue Job**, the job is marked as failed (and no HTTP response is rendered).

All of this happens instantly, with zero boilerplate in your controllers!

---


---
