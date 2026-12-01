# Advanced Configuration And Patterns

## ⚙️ Advanced Configuration & Mechanics

The package behavior can be customized via the `config/errors.php` file.

### 🔒 Data Sanitization (`DataSanitizer` and `Masker`)
Two layers protect your context data before it is written to logs or injected into the Laravel Context:
- The `sanitize` list in the config: `DataSanitizer` recursively replaces the value of every key that **contains** one of these words (case-insensitive) with `[REDACTED]`. Avoid very short words: `'pan'` would also redact `company_id`.
- `#[Sensitive]` on a property (or the `sensitive:` map of `#[WithContext]`): `Masker` applies a specific mask such as `last4` or `email`.

```php
// config/errors.php
'sanitize' => [
    'password',
    'api_token',
    'credit_card',
],
```

The sanitizer is resilient: it automatically converts Closures to `[Closure]`, resolves `Stringable` objects, and casts generic objects to their class names to prevent serialization crashes during logging.

### ⏭️ Pass-Through Exceptions
Some core Laravel exceptions have specific native rendering logic (e.g., `ValidationException` redirecting back with input). These are defined in the `pass_through` array in the config. The `ErrorManager` ignores these entirely, allowing Laravel to handle them natively.

### 🧩 Extending the Pipeline
The package uses a strategy pattern. You can inject your own Detectors, Renderers, or Reporters without modifying the package source.

```php
use Isaidgitmenow\LaravelErrors\Facades\LaravelErrors;

// In a ServiceProvider's boot method
LaravelErrors::addContext(
    MyCustomAppDetector::class,
    MyCustomAppRenderer::class
);

LaravelErrors::addReporter(MyProprietaryReporter::class);
```


---

## 🧩 Custom Detectors, Renderers, and Reporters

The package is built on a strict Strategy pattern, making it infinitely extensible without modifying the core files. You can create your own Detectors, Renderers, and Reporters.

### 1. Creating a Custom Detector and Renderer

Let's say you have a custom mobile app that sends a specific `X-Mobile-App` header, and you want to return a highly specialized XML response for it.

First, implement the `ContextDetectorInterface`:

```php
namespace App\Exceptions\Handlers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ContextDetectorInterface;
use Throwable;

class MobileAppDetector implements ContextDetectorInterface
{
    public function detect(Throwable $e, Request $request): bool
    {
        return $request->hasHeader('X-Mobile-App');
    }
}
```

Next, implement the `ExceptionRendererInterface`:

```php
namespace App\Exceptions\Handlers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MobileAppRenderer implements ExceptionRendererInterface
{
    public function render(Throwable $e, Request $request): ?Response
    {
        $code    = ExceptionInspector::httpCode($e);
        $message = htmlspecialchars(MessageResolver::public($e, $code, config('errors')), ENT_XML1);   // never leaks internal messages

        $xml = "<error><code>{$code}</code><message>{$message}</message></error>";

        return response($xml, $code)->header('Content-Type', 'application/xml');
    }
}
```

#### Marking a Detector as Interactive

If your custom detector represents an **interactive SPA/component context** (like HTMX, Turbo, or a custom WebSocket framework), you should also implement the `InteractiveContextDetector` marker interface. This tells the `ErrorManager` to **never yield to Ignition** in debug mode for this context — because interactive frameworks rely on partial renders, not full-page Ignition error screens.

```php
namespace App\Exceptions\Handlers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ContextDetectorInterface;
use Isaidgitmenow\LaravelErrors\Contracts\InteractiveContextDetector;
use Throwable;

class HtmxDetector implements ContextDetectorInterface, InteractiveContextDetector
{
    public function detect(Throwable $e, Request $request): bool
    {
        return $request->hasHeader('HX-Request');
    }
}
```

> **Note:** The built-in `LivewireDetector`, `InertiaDetector` and `FilamentDetector` already implement `InteractiveContextDetector`. `WebDetector` does not — it intentionally yields to Ignition in debug mode so developers can see the full Ignition error page. Requests that expect JSON never yield to Ignition, so `ApiDetector` keeps returning JSON in debug mode.

### 2. Creating a Custom Reporter

If you want to send errors to a proprietary internal tracking system, implement the `ErrorReporterInterface`:

```php
namespace App\Exceptions\Handlers;

use Illuminate\Support\Facades\Http;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Throwable;

class InternalTrackerReporter implements ErrorReporterInterface
{
    public function shouldReport(Throwable $e): bool
    {
        // Don't track 404s in the internal system
        return \Isaidgitmenow\LaravelErrors\ExceptionInspector::httpCode($e) !== 404;
    }

    public function report(Throwable $e): bool
    {
        // Send to your internal API
        Http::post('https://internal.tracker/api/errors', [
            'error' => $e->getMessage(),
            'context' => \Isaidgitmenow\LaravelErrors\ExceptionInspector::sanitizedContext($e),
        ]);

        return true; // Continue the reporting pipeline
    }
}
```

#### Bypassing Rate Limits for Local Reporters

If your custom reporter is designed purely for local developer tooling (like dumping data to a console or IDE) and you want it to **always** fire even when rate limits are exceeded, simply implement the `BypassesRateLimiting` marker interface:

```php
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\Contracts\BypassesRateLimiting;

class LocalConsoleReporter implements ErrorReporterInterface, BypassesRateLimiting
{
    // ...
}
```

### 3. Registering the Extensions

You can inject your custom logic into the pipeline dynamically. The best place to do this is in the `boot` method of your `AppServiceProvider` (or a dedicated service provider).

Use the `LaravelErrors` facade to prepend your classes:

```php
namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Isaidgitmenow\LaravelErrors\Facades\LaravelErrors;
use App\Exceptions\Handlers\MobileAppDetector;
use App\Exceptions\Handlers\MobileAppRenderer;
use App\Exceptions\Handlers\InternalTrackerReporter;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 1. Add Custom Context (Detector + Renderer)
        // It will be evaluated BEFORE the default ones (like API or Web)
        LaravelErrors::addContext(
            detector: MobileAppDetector::class,
            renderer: MobileAppRenderer::class
        );

        // 2. Add Custom Reporter
        // It runs before the reporters configured in errors.reporters
        LaravelErrors::addReporter(InternalTrackerReporter::class);
    }
}
```

That's it! Your mobile app now receives perfectly formatted XML errors, and your internal tracker receives sanitized error payloads automatically.

---


---

## 🏗️ Building a Custom Detector (Step-by-Step)

If you are building a specific client (like a mobile iOS app) and you want to format errors in a highly specific way just for that client, you can inject a new Detector into the pipeline.

### 1. Create the Detector
Implement `ContextDetectorInterface` to detect your custom environment.

```php
namespace App\Exceptions\Handlers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ContextDetectorInterface;
use Throwable;

class IosAppDetector implements ContextDetectorInterface
{
    public function detect(Throwable $e, Request $request): bool
    {
        // For example, looking for a specific header sent by the iOS app
        return $request->hasHeader('X-iOS-App');
    }
}
```

### 2. Create the Renderer
Implement `ExceptionRendererInterface` to format the response when the detector matches.

```php
namespace App\Exceptions\Handlers;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\Contracts\ExceptionRendererInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class IosAppRenderer implements ExceptionRendererInterface
{
    public function render(Throwable $e, Request $request): ?Response
    {
        return response()->json([
            'ios_alert_title' => 'Error',
            'ios_alert_body' => $e->getMessage()
        ], 500);
    }
}
```

### 3. Register the Pipeline
Bind them together in your `AppServiceProvider`.

```php
namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Isaidgitmenow\LaravelErrors\Facades\LaravelErrors;
use App\Exceptions\Handlers\IosAppDetector;
use App\Exceptions\Handlers\IosAppRenderer;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Add your custom context.
        // It will be evaluated BEFORE the default ones (like API or Web).
        LaravelErrors::addContext(
            detector: IosAppDetector::class,
            renderer: IosAppRenderer::class
        );

        // You can add as many custom detectors as you want!
        // The order in which you call addContext() is the exact order they will be evaluated.
        // All custom detectors run BEFORE the default package detectors.
        LaravelErrors::addContext(
            detector: AndroidAppDetector::class,
            renderer: AndroidAppRenderer::class
        );
    }
}
```

### Order of Evaluation
If you have multiple custom detectors, the `ErrorManager` evaluates them in the **exact order** you call `addContext()`.

Furthermore, **all dynamically added contexts are prepended** to the default pipeline. This means your custom `IosAppDetector` and `AndroidAppDetector` will always be evaluated *before* the package's default `ApiDetector` or `WebDetector`.

Registering a detector that is already in `errors.contexts` replaces its renderer and moves it to the front:

```php
LaravelErrors::addContext(ApiDetector::class, MyApiRenderer::class);   // API errors now use MyApiRenderer
```

---


---

## 🛑 Anti-Spam: Error Rate Limiting (In-Depth)

When an external service goes down or a database connection fails, you can quickly rack up thousands of identical errors in a few seconds. This can exhaust your Sentry/Flare quota, trigger aggressive Slack notifications, and fill up your server's disk space.

This package solves this natively using the `#[RateLimit]` attribute, which counts occurrences in your default cache store.

### How it works
When an exception carrying `#[RateLimit]` is thrown, the `ErrorManager` dynamically wraps your reporters (like `LogReporter`, `NightWatchReporter`) in a `RateLimitedReporter`. Reporters implementing `BypassesRateLimiting` (`XdebugReporter`, `DebugbarReporter`, `AuditReporter`) are never limited.

This operates on a **fixed-window cache strategy**, ensuring that rate limits cannot be indefinitely extended under sustained load. Furthermore, **the cache keys are isolated per reporter class**. This means if you allow 5 errors per minute, `LogReporter` and your `NightWatchReporter` each get their own 5 — they will not exhaust each other's quotas. (All channels of one `#[ReportTo]` are routed by the same `LogReporter`, so they share its quota.)

If the threshold is exceeded, the reporter simply **skips** sending the error to external trackers, but **still executes the Renderers** (so the user still sees the correct 500 API/Inertia/Livewire response).

In production (with `native_throttle` on, the default), the same limit is also registered with Laravel's own `throttle()`: once it is exceeded, Laravel skips the whole report, including its own log line and every reporter. Classes with `#[Audit]` are the exception: Laravel's throttle is not applied to them, so every occurrence is audited, while their other reporters stay limited by `RateLimitedReporter`.

### Example Scenario

Imagine you have a billing process that calls Stripe. If Stripe's API is temporarily unreachable, you don't want 500 Slack messages.

```php
namespace App\Exceptions;

use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;

// Limit to 2 logs every 5 minutes
#[RateLimit(max: 2, intervalInMinutes: 5)]
#[ReportTo('slack')]
#[TranslatedMessage('checkout.payment_gateway_down')]
class PaymentGatewayOfflineException extends Exception
{
    public function __construct(string $message = "Payment provider timeout.")
    {
        parent::__construct($message);
    }
}
```

If 100 users try to checkout within 5 minutes and this exception is thrown 100 times:
1. **Occurrence 1:** Sent to Slack. User sees the translated `checkout.payment_gateway_down` message.
2. **Occurrence 2:** Sent to Slack. User sees the same message.
3. **Occurrence 3 to 100:** **NOT** sent to Slack (Quota saved!). User still sees the same message.

Once the 5-minute interval passes, the rate limiter resets automatically and the next occurrence will be reported to Slack again.

---


---

## ⚡ Performance & Error Cache (Octane / Testing)

Because this package relies heavily on PHP 8 Attributes, it uses PHP's Reflection API to inspect exceptions when they are thrown.

To guarantee zero performance impact in production, the `ExceptionInspector` utilizes an **in-memory static cache** per-request. Once an exception class is reflected, its attributes are cached. If the same exception is thrown again during the lifecycle of the request, the reflection is skipped and the cached attributes are used instantly.

### Automatic Octane & Worker Compatibility

Under **Laravel Octane** (Swoole or RoadRunner) and long-running queue workers, the application stays bootstrapped in memory across many requests or jobs.

The package automatically cleans up per unit of work. The `ErrorsServiceProvider` registers listeners on `\Laravel\Octane\Events\RequestTerminated` (if Octane is installed) as well as queue worker events (`JobProcessing`, `JobProcessed`) to flush caches and memoized state. It deliberately does not flush on `JobExceptionOccurred` or `JobFailed`: the worker fires those before it reports the exception, and flushing there would give the report a new `error_id` and defeat `dontReportDuplicates()`. The state of a failed job is cleared when the next job starts:

```php
// This happens automatically on request and job boundaries:
ExceptionInspector::flushCache();
ErrorIdentity::flush();
app(AttributedExceptionMapper::class)->flush();
```

There is nothing you need to do. If you install `laravel/octane`, the cleanup is wired up for you automatically.

### Manual Cache Flushing (Tests)
In typical Laravel requests, the static cache is naturally destroyed at the end of the request. However, during continuous PHPUnit / Pest tests, state can bleed between tests if the same exception class is used in multiple tests.

You can manually clear the reflection cache at any time by calling:

```php
use Isaidgitmenow\LaravelErrors\ExceptionInspector;

ExceptionInspector::flushCache();
```

**Testing Tip:** If you are testing exceptions in Pest or PHPUnit and asserting different attributes dynamically on the same exception class, you should call `flushCache()` in your `tearDown()` or `afterEach()` hooks:

```php
// Pest Example
afterEach(function () {
    \Isaidgitmenow\LaravelErrors\ExceptionInspector::flushCache();
});
```

---


---

## 🤯 Exotic Use Cases & Advanced Patterns

Because the package separates **Context Detection**, **Rendering**, and **Reporting**, you can use it to build incredibly advanced, enterprise-grade exception workflows.

Here are a few "exotic" ways you can use the package to supercharge your application:

### 1. The "Live-State" External API Context
The `#[WithContext]` attribute doesn't just read static variables. Because it maps to a method on your Exception class, that method can actually **perform API calls** to gather the exact state of the world at the moment of failure!

Imagine a Stripe subscription charge fails. Instead of just logging "Payment Failed", your exception can query Stripe in real-time and attach the customer's balance to the Slack log!

```php
use Exception;
use Stripe\StripeClient;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

#[ReportTo('billing-alerts')]
class StripeChargeFailedException extends Exception
{
    public function __construct(
        public string $stripeCustomerId,
        public int $attemptedAmount,
        string $message = "Charge failed"
    ) {
        parent::__construct($message);
    }

    #[WithContext]
    public function gatherStripeIntel(): array
    {
        // 🚀 Fetch real-time data from Stripe when the exception is reported!
        $stripe = new StripeClient(config('services.stripe.secret'));
        $customer = $stripe->customers->retrieve($this->stripeCustomerId);

        return [
            'attempted_amount' => $this->attemptedAmount,
            'customer_email'   => $customer->email,
            'account_balance'  => $customer->balance,
            'is_delinquent'    => $customer->delinquent,
            'action_required'  => 'Please contact customer to update card.',
        ];
    }
}
```
**Result:** When the exception is reported, the package calls `gatherStripeIntel()` once, talks to Stripe, and (with `LogReporter` enabled) your Slack `billing-alerts` channel receives an incredibly detailed forensic report!

If Stripe is unreachable and the method throws, the exception is still reported: the method is skipped, listed under `__context_failed` in the context, and the failure is logged once per minute through the package's critical log.

### 2. The "Self-Healing" Reporter (Auto-Restarting Workers)
Reporters don't just have to send logs. A Reporter is just a class that implements `ErrorReporterInterface`. You can create a **Self-Healing Reporter** that detects specific critical exceptions and executes terminal commands to fix the server automatically!

```php
use Illuminate\Support\Facades\Artisan;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Throwable;

class SelfHealingReporter implements ErrorReporterInterface
{
    public function shouldReport(Throwable $e): bool
    {
        // Only trigger self-healing for Database Connection timeouts
        return $e instanceof \Illuminate\Database\QueryException &&
               str_contains($e->getMessage(), 'server has gone away');
    }

    public function report(Throwable $e): bool
    {
        // 🚀 Auto-restart the queue workers to re-establish DB connections!
        Artisan::call('queue:restart');

        // Return true to allow the next Reporter (e.g. Slack) to also run,
        // so you get a message saying "DB died, but I restarted the queues!"
        return true;
    }
}
```
Register this in `config/errors.php` inside the `'reporters'` array, and your app will literally fix itself before PagerDuty even rings!

### 3. Dynamic Channel Routing based on Severity
What if you want to route an exception to a different Slack channel based on how much money is involved?
You can't do this with a static `#[ReportTo('channel')]` attribute. Instead, you build a **Dynamic Routing Reporter**:

```php
use Illuminate\Support\Facades\Log;
use Isaidgitmenow\LaravelErrors\Contracts\ErrorReporterInterface;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Throwable;

class FinancialRoutingReporter implements ErrorReporterInterface
{
    public function shouldReport(Throwable $e): bool
    {
        return $e instanceof TransactionFailedException;
    }

    public function report(Throwable $e): bool
    {
        $context = ExceptionInspector::sanitizedContext($e);

        // 🚀 Dynamic routing logic!
        if ($e->amount > 10000) {
            Log::channel('ceo-alerts')->critical("WHALE ALERT: {$e->getMessage()}", $context);
        } else {
            Log::channel('dev-team')->warning("Standard failure: {$e->getMessage()}", $context);
        }

        return true;
    }
}
```

### 4. Structured Inertia Error Handling
Because `InertiaRenderer` renders dedicated error components with structured props (`status`, `message`, `code`, `error_id`), you can build responsive, application-level error UI.

If an exception is thrown because a user's subscription expired:

```php
#[HttpCode(402)] // Payment Required
#[ErrorCode('SUBSCRIPTION_EXPIRED')]
#[TranslatedMessage('billing.subscription_expired')] // "Your subscription has expired. Please renew to continue."
class SubscriptionExpiredException extends Exception {}
```

In your Inertia error component (`ErrorPage.vue`):
```vue
<script setup>
defineProps({
  status: Number,
  message: String,
  code: String,
  error_id: String,
})
</script>

<template>
  <div class="error-modal" v-if="status === 402 && code === 'SUBSCRIPTION_EXPIRED'">
    <h2>Subscription Expired</h2>
    <p>{{ message }}</p>
    <a href="/billing/checkout" class="btn btn-primary">Renew Now</a>
    <small>Error reference: {{ error_id }}</small>
  </div>
</template>
```

By viewing exceptions not as "crashes", but as **rich data objects**, this package allows you to build completely seamless, interactive, and self-healing applications!

---


---

## 🌐 Advanced API: Complying with JSON:API Specification

Many modern APIs adhere to the strict [JSON:API Specification](https://jsonapi.org/format/#errors). By default, the package returns `{ "message", "errors", "code", "error_id" }` (or RFC 9457 Problem Details when `problem_details.enabled` is on).

With this package, you can instantly upgrade your entire application to output strictly compliant JSON:API errors with the `json_formatter` option, combined with the exception attributes!

### 1. Register the Custom Formatter
Create an invokable formatter and point `json_formatter` at it in `config/errors.php`:

```php
// config/errors.php
'json_formatter' => \App\Errors\JsonApiErrorFormatter::class,
```

```php
namespace App\Errors;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Throwable;

final class JsonApiErrorFormatter
{
    public function __invoke(Throwable $e, Request $request): array
    {
        $httpCode = ExceptionInspector::httpCode($e);
        $message  = MessageResolver::public($e, $httpCode, config('errors'));   // translated, never leaks internals
        $context  = ExceptionInspector::sanitizedContext($e);                 // Extracted from #[WithContext]

        return [
            'errors' => [
                [
                    'status' => (string) $httpCode,
                    'title'  => class_basename(ExceptionInspector::origin($e)),
                    'detail' => $message,
                    'meta'   => empty($context) ? null : $context,
                ]
            ]
        ];
    }
}
```

The HTTP status of the response is still taken from the exception.

### 2. Throw your exceptions normally

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[HttpCode(403)]
#[TranslatedMessage('api.insufficient_permissions')]
#[WithContext(['requiredRole'])]
class UnauthorizedActionException extends \Exception
{
    public function __construct(public string $requiredRole)
    {
        parent::__construct("User lacks the required role to perform this action.");
    }
}
```

### 3. The Result
When this exception is thrown in an API request, the client receives the beautifully formatted, JSON:API compliant response:

**HTTP Status: 403 Forbidden**
```json
{
    "errors": [
        {
            "status": "403",
            "title": "UnauthorizedActionException",
            "detail": "You do not have permission to perform this action.",
            "meta": {
                "requiredRole": "super-admin"
            }
        }
    ]
}
```
This guarantees that **every single exception** thrown in your application will conform to your company's API contract natively, without repeating formatting logic in your controllers!

---


---
