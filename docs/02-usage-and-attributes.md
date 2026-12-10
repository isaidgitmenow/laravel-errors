# Usage And Attributes

## 🎯 Which Error Archetype Do You Need?

Exception design starts with one decision:

### Archetype A: The Simple Error (Client Mistake / 4xx)
- **Decision:** A client-side mistake occurred (validation, resource not found, forbidden action). You want a clean HTTP status and public message, with **zero log or tracker noise**.
- **Generate Command:**
  ```bash
  php artisan make:error ActionRejected --type=simple --http=400
  ```
- **Generated Skeleton:**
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

### Archetype B: Monitored Error With Error Object (Server / External / $previous)
- **Decision:** A server error occurred or you caught a failure from an external SDK/database (`catch (\Throwable $e)`). You need to **pass that error object forward** (`$previous: $e`), attach **debug context**, mask secrets with `#[Sensitive]`, and alert Slack/Sentry.
- **Generate Command:**
  ```bash
  php artisan make:error OperationFailed --type=monitored --report=slack --report-env=production
  ```
- **Generated Skeleton:**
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
- **Usage When Wrapping Caught Exceptions** (after uncommenting the parameters in `[1]` and listing them in `#[WithContext(['entityId', 'secretToken'])]`):
  ```php
  try {
      $service->execute();
  } catch (\Throwable $e) {
      throw new OperationFailed(
          entityId: 101,
          secretToken: 'sk_live_abc123456789',
          previous: $e // <-- Preserves the root-cause exception object
      );
  }
  ```

---

## 📖 The Attributes API Reference

Instead of writing logic inside your exception classes or the global handler, you decorate your exceptions with attributes.

> [!NOTE]
> **Class attributes are inherited.** PHP does not inherit attributes, but the package walks the parent classes: a subclass of a `#[HttpCode(402)]` exception is also a 402, a subclass of a `#[DontReport]` exception is not reported, and so on. This matches Laravel, whose `map()`, `dontReport()` and `level()` already apply to subclasses. When a subclass declares the same attribute, the subclass wins.
>
> ```php
> #[HttpCode(402)]
> abstract class PaymentException extends \RuntimeException {}
>
> class CardDeclinedException extends PaymentException {}      // 402
>
> #[HttpCode(409)]
> class DuplicatePaymentException extends PaymentException {}  // 409
> ```

> [!NOTE]
> **In an exception chain, the thrown exception wins.** The package walks `getPrevious()` from the exception you threw and uses the **first** one that carries attributes. When you wrap an attributed exception in another attributed exception, the outer one decides the status, message, error code, log level and `#[DontReport]`:
>
> ```php
> throw new OrderFailedException('Order failed', previous: $cardDeclined);   // OrderFailedException's attributes apply
> ```
>
> Only **framework wrappers** pass the cause's attributes through: the classes in `errors.pass_through_chain_wrappers` (by default Laravel's `ViewException`, which wraps anything thrown inside a Blade view). Any other exception without attributes is a new error of its own: it does not inherit the cause's status, message, error code, log level, `#[DontReport]`, `#[Audit]`, `#[RateLimit]` or `#[ReportTo]`. The cause's `#[WithContext]` data is still attached to the report.
>
> ```php
> throw new LogicException('Ledger out of sync', previous: $cardDeclined);   // reported as a 500, even if CardDeclined is #[DontReport]
> ```

### `#[HttpCode(int $code)]`
Defines the HTTP status code returned to the client.

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

#[HttpCode(402)]
class PaymentFailedException extends \RuntimeException {}
```

### `#[DontReport]`
Prevents the exception from being sent to external trackers (Log files, Sentry, Flare).

```php
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;

#[DontReport]
class UserCancelledActionException extends \Exception {}
```

### `#[ReportTo(string|array $channels, array $environments = [])]`
Routes the exception log to specific logging channels defined in your `config/logging.php`. Routing is done by `LogReporter`, which you must add to `errors.reporters`; Laravel still writes its own line on the default channel. Routing is done by `LogReporter`, which you must add to `errors.reporters`; Laravel still writes its own line on the default channel.

```php
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;

// Always report to a specific channel:
#[ReportTo(['slack', 'emergency_file'])]
class CriticalDatabaseFailureException extends \Exception {}

// Only report in production — silent in staging/local:
#[ReportTo('slack', environments: ['production'])]
class BillingGatewayException extends \Exception {}

// Multi-channel, multi-environment:
#[ReportTo(['slack', 'pagerduty'], environments: ['production', 'staging'])]
class DatabaseReplicationLagException extends \Exception {}
```

When `environments` is non-empty, the `ExceptionInspector` checks `app()->environment($environments)` before returning the channels. If the current environment is not in the list, `reportToChannels()` returns `null` and the `LogReporter` skips the channel routing — no Slack noise in local or staging, full alerts in production. Laravel's own default log line is still written.

See [Environment-Specific Reporting](04-reporters-and-integrations.md#environment-specific-reporting) for a full walkthrough.

### `#[TranslatedMessage(string $key, array $params = [], ?string $choice = null)]`
Provides a user-friendly, translated error message key. Filament, Inertia, and API renderers will prioritize this message to present a safe error to the frontend.

```php
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;

#[TranslatedMessage('errors.billing.card_declined')]
class CardDeclinedException extends \Exception {}
```

`$params` maps placeholders to public properties or methods of the exception. A parameter method that throws is replaced with an empty string and logged once through the package's critical log; the exception is still mapped, reported and rendered.

### `#[WithContext(array $properties = [], array $sensitive = [])]`
Extracts the public properties you **list** from your exception class (and, on methods, the arrays they return).
1. The data is pushed into Laravel's global context via `Context::push('errors', ...)`.
2. Sentry, Flare, and your Log files will automatically pick this up.
3. Values are masked by `#[Sensitive]` or the `sensitive` map, and any key matching the `config/errors.php` `sanitize` list is replaced with `[REDACTED]`.

Only the listed properties are extracted. A bare `#[WithContext]` on the class extracts **no** properties; this is deliberate, because inherited public properties (for example `ValidationException::$validator`, which holds the raw request input) would otherwise leak into your logs.

The `sensitive` map masks values by key:
- on the **class**, it applies to the listed properties and to the arrays returned by every `#[WithContext]` method;
- on a **method**, it applies only to the array returned by that method.

`#[Sensitive]` on a property takes precedence over a class-level mask for that property.

If a `#[WithContext]` method throws (a `null` relation, an unreachable API), the package skips that method, logs the failure once per minute through its critical log, and lists the method under the `__context_failed` key. The rest of the context, every reporter (including `AuditReporter`) and Laravel's own log line still run.

```php
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[WithContext(['userId', 'transactionId'])]
class PaymentFailedException extends \RuntimeException
{
    public function __construct(
        public int $userId,
        public string $transactionId,
        string $message = ""
    ) {
        parent::__construct($message);
    }
}
```

On methods, the returned array is merged into the context when the exception is reported:

```php
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

class PayoutFailedException extends \RuntimeException
{
    public function __construct(private string $iban, private string $bank)
    {
        parent::__construct('Payout failed.');
    }

    #[WithContext(sensitive: ['iban' => 'last4'])]   // masks only this method's 'iban' key
    public function bankDetails(): array
    {
        return ['iban' => $this->iban, 'bank' => $this->bank];
    }
}
```

### `#[RateLimit(int $max, int $intervalInMinutes = 5, string $by = 'location')]`
Protects your error trackers from being flooded (e.g., when a database goes down). If this exception occurs more than `$max` times within `$intervalInMinutes`, subsequent occurrences will be suppressed from reporters.

`$by` decides what counts as "the same error": `'location'` (class + file + line, the default), `'class'`, `'message'` (class + message) or `'code'` (the `#[ErrorCode]`, falling back to the class).

On an `#[Audit]` exception, `#[RateLimit]` limits the other reporters but never the audit trail: `AuditReporter` is not rate-limited, and Laravel's native `throttle()` is not registered for audited classes.

```php
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;

#[RateLimit(max: 5, intervalInMinutes: 1)] // Max 5 logs per minute
class ThirdPartyApiTimeoutException extends \Exception {}
```

### `#[Audit(string $retention, string $category)]`
Marks the exception to be stored in an immutable audit trail sink (useful for financial or security records).

```php
use Isaidgitmenow\LaravelErrors\Attributes\Audit;

#[Audit(retention: '7 years', category: 'billing')]
class PaymentFailedException extends \Exception {}
```

`retention` is validated when the attribute is read: it must be an interval Carbon understands (`'7 years'`, `'90 days'`, `'30d'`, `'P7Y'`), at most 32 characters (the size of the `retention` column). A typo such as `'7 yeras'` makes `errors:cache`, `errors:doctor` and the attribute scan fail, instead of silently skipping every audit record at runtime.

An audited exception is always audited, even when something else says not to report it: `#[DontReport]` on the class or on a parent class (also with `integrate_with_laravel.dont_report`), or `#[RateLimit]` (also with `native_throttle`). Only the audit runs for a `#[DontReport]` + `#[Audit]` exception; the other reporters and Laravel's log line stay silent.

### `#[ErrorCode(string $code, ?string $type = null, ?string $title = null)]`
Defines a specific, RFC 9457 compliant error code (must be `SCREAMING_SNAKE_CASE`, 3–64 chars). `$type` and `$title` are optional; if omitted, type defaults to `{type_base_url}/{kebab-code}` and title defaults to humanized code title.

```php
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;

#[ErrorCode(code: 'INSUFFICIENT_FUNDS', type: 'https://docs.api.com/errors/funds', title: 'Insufficient Funds')]
class InsufficientFundsException extends \Exception {}
```

### `#[LogAs(string $level)]`
Overrides the default `error` log level (e.g., changes it to `critical`, `warning`, `info`, `notice`, `debug`).

```php
use Isaidgitmenow\LaravelErrors\Attributes\LogAs;

#[LogAs('critical')]
class SecurityBreachException extends \Exception {}
```

### `#[Sensitive(string $mask = 'full')]`
Used on public properties inside the exception class to automatically mask their value before they are logged or added to the context. Supported masks: `full` (the default, outputs `[REDACTED]`), `first_last` (`j***n`), `last4` (`****1234`), `email` (`j***@example.com`), `hash` (`hmac:` + 12 hex chars of an HMAC-SHA256 keyed with your `APP_KEY`), and `length` (`[REDACTED:16]`). Any other value throws when the attribute is read.

Masks count characters, not bytes, so multibyte values (`ștefan@x.ro` → `ș***@x.ro`) stay valid UTF-8. A `Stringable` value whose `__toString()` throws (for example a model whose relation is not loaded) is replaced with `[REDACTED]`; the rest of the context is kept. Context values that are not valid UTF-8 are repaired (invalid bytes become `U+FFFD`) before they reach logs, the audit sink or a JSON response.

```php
use Isaidgitmenow\LaravelErrors\Attributes\Sensitive;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;

#[WithContext(['cardNumber'])]
class CardDeclinedException extends \Exception {
    public function __construct(
        #[Sensitive('last4')]
        public string $cardNumber
    ) {
        parent::__construct("Card declined.");
    }
}
```

### `#[RetryAfter(int $seconds)]`
Allows you to attach a `Retry-After` HTTP header automatically to the response. Useful for rate-limiting exceptions or maintenance modes.

```php
use Isaidgitmenow\LaravelErrors\Attributes\RetryAfter;

#[RetryAfter(60)] // Wait 60 seconds
class ApiRateLimitExceededException extends \Exception {}
```

---


---

## 💡 The Ultimate Exception Example

Combine attributes to create highly specific, self-documenting exception behaviors:

```php
#[HttpCode(429)]
#[TranslatedMessage('errors.rate_limited')]
#[WithContext(['userId', 'attemptCount'])]
#[RateLimit(max: 1, intervalInMinutes: 10)] // Only log the first occurrence every 10 mins
#[ReportTo('slack_alerts')]
class UserRateLimitedException extends \Exception
{
    public function __construct(
        public int $userId,
        public int $attemptCount
    ) {
        parent::__construct("User rate limited");
    }
}
```


---

## 🤔 Do I Still Need `try/catch`?

A common question when adopting this package is whether you still need to use `try/catch` blocks in your application code.

The short answer is: **No for fatal errors, Yes for recovery/fallback.**

This package changes how you view errors: they are no longer just "code crashes", but declarative communication tools.

### 1. When you NO LONGER need `try/catch` (95% of cases)
Traditionally, you would catch an exception just to log it and return a formatted HTTP response. **You no longer need to do this.** If the goal is to stop execution and show an error, just `throw`.

❌ **The Old Way (Messy Controllers):**
```php
public function processPayment()
{
    try {
        $stripe->charge($amount);
    } catch (Exception $e) {
        Log::channel('slack')->error("Payment failed: " . $e->getMessage());
        return response()->json(['message' => 'Payment failed. Try again.'], 422);
    }
}
```

✅ **The New Way (Clean Controllers):**
```php
public function processPayment()
{
    if ($stripeFails) {
        // Just throw it! The package handles the Slack log and the HTTP response.
        throw new PaymentFailedException($amount);
    }
}
```

### 2. When you STILL need `try/catch` (Fallback Logic)
You only need `try/catch` when you **do not** want the application to stop, but instead want to attempt a "Plan B".

**Example A: Graceful Degradation (Fallback)**
If an external API goes down, you might want to load stale data from Cache instead of showing an error page.
```php
try {
    $rate = Api::getExchangeRate();
} catch (ConnectionException $e) {
    // We catch the error so the app DOES NOT crash. We use a fallback instead.
    $rate = Cache::get('last_known_rate');
}
```

**Example B: Database Rollbacks**
When performing complex DB operations, you need to catch exceptions to rollback the transaction. However, you should still `throw` the exception at the end of the catch block so the package can process it!
```php
DB::beginTransaction();

try {
    $user->update([...]);
    $invoice->generate([...]);
    DB::commit();
} catch (Exception $e) {
    DB::rollBack(); // 1. Revert database changes

    // 2. Throw a decorated exception so the package can log it and notify the user!
    //    Pass the original as $previous so its stack trace stays in the log.
    throw new DatabaseTransactionFailedException(previous: $e);
}
```

**Example C: Loop Continuation (Partial Failures)**
When processing a batch of items (like a CSV import or sending newsletters), you don't want one bad row to abort the entire job.
```php
foreach ($users as $user) {
    try {
        $this->newsletterService->sendTo($user);
    } catch (EmailBouncedException $e) {
        // Log this specific failure, but DO NOT stop the loop!
        // Laravel's report() helper runs the full pipeline (Laravel's log line + the package reporters):
        report($e);

        continue; // Process the next user
    }
}
```

**Example D: Exception Translation (Wrapping 3rd Party Errors)**
If a vendor package throws a generic exception (which you cannot decorate because you don't own the code), you can catch it and throw your own decorated exception instead.
```php
try {
    $mailchimp->subscribe($email);
} catch (\Mailchimp\Exceptions\TimeoutException $e) {
    // Catch the generic 3rd party exception and throw our own decorated one
    throw new NewsletterSubscriptionFailedException($email, $e);
}
```

By embracing the **"Fail Fast"** principle, your controllers and services will become incredibly thin. Just `throw` the decorated exceptions and let the package do the heavy lifting!

---


---
