# Exception Handling Mechanics

## 🚧 Bypassing the Pipeline: Native Laravel Exceptions

You might be wondering: *"What happens when Laravel throws a `ValidationException` (422) during form validation, an `AuthorizationException` (403) from a Gate, or a `NotFoundHttpException` (404) for a missing page? Will the package intercept them and log them as 500 errors?"*

The answer is **No**. The package has a built-in `pass_through` mechanism defined in `config/errors.php`. This array comes pre-configured with all of Laravel's core HTTP and routing exceptions:

```php
'pass_through' => [
    \Illuminate\Validation\ValidationException::class,
    \Illuminate\Auth\AuthenticationException::class,
    \Illuminate\Auth\Access\AuthorizationException::class,
    \Symfony\Component\HttpKernel\Exception\HttpException::class, // Catches 404s, 405s, 429s, etc.
    \Illuminate\Database\Eloquent\ModelNotFoundException::class,  // Catches User::findOrFail()
    \Illuminate\Session\TokenMismatchException::class,            // Catches CSRF failures
    \Illuminate\Http\Exceptions\HttpResponseException::class,
],
```

When the `ErrorManager` encounters an exception that is an `instanceof` any class listed in this array, it immediately halts its own pipeline and **yields full control back to Laravel's native exception handler**.

This guarantees that form validation redirects, `$errors` bags, unauthenticated redirects, 403 Forbidden pages, and standard 404 Not Found pages work exactly as they normally do in standard Laravel, without triggering false alarms in your Slack channel or error logs!

### 🔌 Dynamic Pass-Through at Runtime

The `pass_through` config is great for your own application, but it requires editing the published config file. If you are a **package author** and want your internal exceptions to always bypass the pipeline without forcing the user to touch their config, use the static `passThrough()` method:

```php
// In your package's ServiceProvider boot() method:
use Isaidgitmenow\LaravelErrors\ErrorManager;
use Isaidgitmenow\LaravelErrors\Facades\LaravelErrors;

// Via the ErrorManager directly:
ErrorManager::passThrough(MyVendorInternalException::class);

// Or via the Facade:
LaravelErrors::passThrough(MyVendorInternalException::class);
```

This merges your exceptions into the pass-through list at runtime, without requiring the end user to publish and edit `config/errors.php`. The runtime list lives on the container's `ErrorManager` singleton, separate from the config array, so both are always respected.

**Application developers** can also use this for one-off registrations inside `AppServiceProvider::boot()`:

```php
public function boot(): void
{
    // Bypass the pipeline for a third-party exception you cannot decorate
    LaravelErrors::passThrough(\Vendor\Package\SomeInternalException::class);
}
```

---


---

## 🚦 The "Pass Through" Exceptions (Complete List)

By default, the package ships with a pre-configured `pass_through` array in `config/errors.php`. When an exception listed here is thrown, the package **immediately stops its own pipeline** and lets Laravel handle it natively.

Here is the complete list and *why* they are bypassed:

1. **`\Illuminate\Validation\ValidationException::class`**
   - **Why:** Thrown by FormRequests. Bypassing it ensures your `$errors` variable is populated in Blade and that API users receive the standard 422 JSON response.
2. **`\Illuminate\Auth\AuthenticationException::class`**
   - **Why:** Thrown when a guest visits a protected route. Bypassing it ensures the user gets redirected to `/login` (Web) or receives a 401 response (API) natively.
3. **`\Illuminate\Auth\Access\AuthorizationException::class`**
   - **Why:** Thrown when a Gate or Policy fails. Bypassing it ensures Laravel renders a standard 403 Forbidden page instead of logging a 500 Server Error.
4. **`\Symfony\Component\HttpKernel\Exception\HttpException::class`**
   - **Why:** The base class for all HTTP errors (`NotFoundHttpException`, `TooManyRequestsHttpException`, etc.). Bypassing this guarantees that 404s and Rate Limits are handled by Laravel natively.
5. **`\Illuminate\Database\Eloquent\ModelNotFoundException::class`**
   - **Why:** Thrown by `User::findOrFail($id)`. Laravel natively converts this to a 404 Not Found. Bypassing it prevents false-positive 500 error logs.
6. **`\Illuminate\Session\TokenMismatchException::class`**
   - **Why:** Thrown when a CSRF token expires. Bypassing it lets Laravel show the standard 419 Page Expired template.
7. **`\Illuminate\Http\Exceptions\HttpResponseException::class`**
   - **Why:** An internal Laravel exception used to abruptly halt execution and return a raw Response object. Must be bypassed.

### Interacting with Pass-Through Exceptions (Injecting Custom Logic)

If you have a strict requirement to log or customize the response of a native Laravel exception, you have full control!

Because you cannot add PHP 8 Attributes directly to native classes (like `ModelNotFoundException`), the most elegant way to handle them is to **catch them and translate them into your own Decorated Exceptions**.

Here is the step-by-step example for all native errors:

#### Step 1: Remove the Exception from `pass_through`
First, open `config/errors.php` and delete the exception you want to intercept (e.g., `ModelNotFoundException`) from the `pass_through` array.

#### Step 2: Create a Decorated Exception
Create a custom exception that extends `Exception` (or the native exception) and add your package attributes:

```php
use Exception;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;

#[HttpCode(404)]
#[ReportTo('slack')] // We want Slack to know when a model is not found!
#[TranslatedMessage('errors.resource_not_found')] // a translation key, e.g. in lang/en/errors.php
class CustomResourceNotFoundException extends Exception {}
```

#### Step 3: Translate it in `bootstrap/app.php`
Use Laravel's `map()` hook to turn the native exception into your decorated one. Laravel applies `map()` before both reporting and rendering, so the package only ever sees your exception:

```php
// bootstrap/app.php
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Auth\Access\AuthorizationException;

->withExceptions(function (Exceptions $exceptions) {

    // Example 1: Translating a Model Not Found Error
    $exceptions->map(ModelNotFoundException::class, fn (ModelNotFoundException $e) =>
        new CustomResourceNotFoundException('Model missing: ' . $e->getModel(), previous: $e)
    );

    // Example 2: Translating a 403 Gate/Policy Error
    $exceptions->map(AuthorizationException::class, fn (AuthorizationException $e) =>
        new CustomSecurityBreachException('Unauthorized access attempt!', previous: $e)
    );

    // Finally, load the package
    \Isaidgitmenow\LaravelErrors\ErrorHandler::handle($exceptions);
})
```

> [!WARNING]
> Do not `throw` a new exception from a `renderable()` / `render()` callback: by then the original exception has already been reported, and an exception thrown while rendering escapes Laravel's handler.

**Why is this brilliant?**
The package receives your `CustomResourceNotFoundException` directly. It sees the `#[ReportTo('slack')]` attribute, sends the notification to your Slack channel (with `LogReporter` enabled), evaluates the Context Detectors, and returns a perfectly formatted 404 Inertia page or API JSON response!

This pattern works for any pass-through exception you want to decorate. `HttpResponseException` is the exception to it: it already carries the response Laravel must send.

---


---

## 🔗 Integrating with Laravel's Handler (`integrate_with_laravel`)

`ErrorHandler::handle()` always routes reporting and rendering through the package. The `integrate_with_laravel` flags in `config/errors.php` additionally translate attributes into Laravel's own Handler registrations.

`map_http_code` never wraps an exception that is in `pass_through` (by default `ValidationException`, `AuthenticationException`, `AuthorizationException`, Symfony's `HttpException`, `ModelNotFoundException`, `TokenMismatchException` and `HttpResponseException`), even if a subclass carries `#[HttpCode]`, `#[ErrorCode]` or `#[TranslatedMessage]`: Laravel keeps building its own response (field errors, login redirect, status and headers), and those attributes are ignored. `errors:doctor` warns about such classes; remove the class from `pass_through` if you want the attributes to apply. A `map()` you registered yourself for an attributed class, before `ErrorHandler::handle()`, is kept. Other exceptions that implement `HttpExceptionInterface` keep their own headers, also when a package renderer builds the response. The wrapper extends `\Exception`, not `\RuntimeException`, so rules you register for `RuntimeException` do not apply to mapped exceptions of other classes.


| Flag | What it registers |
|---|---|
| `map_http_code` | A `map()` per attributed class (`#[HttpCode]`, `#[TranslatedMessage]` or `#[ErrorCode]`) that turns the exception into an `AttributedHttpException` carrying the status, public message and headers. |
| `dont_report` | A per-instance check for `#[DontReport]` classes (wrapped exceptions use a `ShouldntReport` wrapper; the check covers the ones `map_http_code` leaves unwrapped, such as `Responsable` exceptions): `dontReportWhen()` on Laravel 12+, and on Laravel 11 (which has no `dontReportWhen()`) a `throttle()` callback that returns an always-losing `Lottery` for them, Laravel's only per-instance "don't report" hook there. It is placed first among the throttle callbacks, so a `throttle()` your app registered earlier does not bypass it. |
| `json_decision` | `shouldRenderJsonWhen()` through `HandlerSlots` and `api_prefixes`. |

### `map_http_code` and your own Handler hooks

Once an exception is mapped, Laravel's Handler sees the wrapper, not your class. The package reapplies your hooks to the original exception, so these keep working with the class you wrote them for:

```php
->withExceptions(function (Exceptions $exceptions) {
    ErrorHandler::handle($exceptions);

    $exceptions->dontReport([PaymentFailed::class]);                               // checked against the original
    $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof PaymentFailed);  // called with the original (Laravel 12+)
    $exceptions->report(fn (PaymentFailed $e) => Slack::send($e->getMessage()));    // receives the original
    $exceptions->render(fn (PaymentFailed $e, Request $r) => response('...', 402)); // receives the original
})
```

`report()` and `render()` callbacks keep the order they would have without mapping. Callbacks registered **before** `ErrorHandler::handle()` run before the package's pipeline (a `report()` callback returning `false` stops it, a `render()` callback's response wins). Callbacks registered **after** it run after the pipeline, so a render callback there is only reached when the package renders nothing (for example when it yields to Ignition in debug mode).

The "don't report" decision is taken when the exception is mapped: if Laravel would ignore the original, the package uses its `ShouldntReport` wrapper. This works the same on Laravel 11, 12 and 13. Laravel's own "never report" rules therefore still apply to the original class: an attributed exception that implements `ShouldntReport`, or that Laravel ignores internally (for example a subclass of Symfony's `HttpException`), is not reported after mapping either.

Two hooks are **not** forwarded: `level()` and `throttle()` registered for the original class do not match the wrapper. Declare them on the class instead with `#[LogAs]` and `#[RateLimit]`.

### `#[Audit]` always reaches the pipeline

Laravel-level suppression never drops an audit record:

- With `dont_report`, a subclass carrying `#[Audit]` under a `#[DontReport]` parent is still passed to the package, which runs only `AuditReporter` for it. The parent itself stays suppressed natively, on every Laravel version.
- With `native_throttle` (production), `throttle()` returns no limit for audited classes. Their other reporters are still limited by `RateLimitedReporter`.

---

## 🤷‍♂️ Handling Generic (Un-decorated) Exceptions

What happens if you (or a third-party package) throw a raw exception without any of our custom attributes?

```php
throw new \Exception("Something broke!");
```

The package is smart enough to handle this perfectly!
1. It defaults to an **HTTP 500** status code.
2. It sends the log to your default logging channel (via Laravel's standard Log facade).
3. Most importantly: **It still uses the Context Renderers!**

This means if a raw `PDOException` is thrown during a **Livewire** request, the Livewire integration will still intercept it and return a safe payload with a generic message instead of a crashing HTML stack trace. Your app's frontend stays resilient even for unexpected, un-decorated errors!

---


---

## 📝 A Note on API Form Requests (`ValidationException`)

If you are building an API and using Laravel's `FormRequest` classes, you might wonder what happens when a user submits invalid data. Does the package log the error? Does it change the 422 JSON response?

By default, **No.** `\Illuminate\Validation\ValidationException::class` is in the `pass_through` array.

When validation fails in a Form Request:
1. Laravel throws a `ValidationException`.
2. The `ErrorManager` sees it in the `pass_through` array and ignores it.
3. It is **not** logged to Slack, Flare, or your log files.
4. Laravel natively takes over and returns the standard `422 Unprocessable Entity` JSON response with the `$errors` bag.

### Opt-in: Unified RFC 9457 Validation Responses
If you want 422 Validation errors automatically formatted into the same **RFC 9457 Problem Details** standard as your other API exceptions, you do not need to remove it from `pass_through`. Simply enable the built-in option in `config/errors.php`:

```php
'problem_details' => [
    'enabled'          => true,
    'unify_validation' => true,
],
```

When enabled, `ErrorHandler` registers `ValidationProblemRenderer`. For requests that expect JSON it returns an `application/problem+json` payload (`type`, `title`, `status`, `detail`, `instance`, `code: "VALIDATION_FAILED"`, `error_id`) plus Laravel's usual `errors` object of field names and messages. Non-JSON requests keep Laravel's redirect with the error bag.

---


---

## 🛡️ Working with Gates & Permissions (`AuthorizationException`)

When you use Laravel's native authorization features (like **Gates** or **Policies**), Laravel automatically throws an `\Illuminate\Auth\Access\AuthorizationException` if the user is not allowed to perform an action.

Because this package is designed to intercept unhandled exceptions, you might wonder: *"Will my 403 Forbidden errors get logged as 500 Server Errors in Slack?"*

**By default, NO!** The package handles this gracefully because `AuthorizationException` is included in the `pass_through` array in `config/errors.php`:

```php
'pass_through' => [
    \Illuminate\Validation\ValidationException::class,
    \Illuminate\Auth\AuthenticationException::class,
    \Illuminate\Auth\Access\AuthorizationException::class, // <-- Ignores Policy/Gate failures!
],
```

### How to use Gates/Policies with this package
You don't need to change anything about how you write your code. Just use Laravel's native authorization methods:

```php
// In a Controller
public function destroy(Post $post)
{
    // If this fails, Laravel throws AuthorizationException.
    // Our package ignores it, and Laravel natively returns a 403 response!
    Gate::authorize('delete', $post);

    $post->delete();
}
```

**What if I WANT to log authorization failures?**
If you are building a high-security application (like banking) and you actively *want* to be notified on Slack whenever someone attempts an unauthorized action, you can remove `AuthorizationException::class` from the `pass_through` array.

Then, you can map the native exception to your custom attributes using the package's pipeline, or simply create a custom exception for security breaches:

```php
// Throw a decorated exception for security breaches instead of a standard Gate!
if (Gate::denies('delete', $post)) {
    throw new SecurityBreachException('User attempted to delete a post they do not own!');
}
```

---


---

## 🌍 Translated Error Messages Example

When building user-facing applications, showing a raw backend exception message (e.g., `SQLSTATE[23000]: Integrity constraint violation`) is a terrible user experience.

The `#[TranslatedMessage]` attribute allows you to bind a Laravel translation key directly to an exception. **All frontend renderers** (API, Livewire, Inertia, Filament) automatically prioritize this translated message over the raw exception message.

### Usage

First, define your translation in Laravel's `lang` directory (e.g., `lang/en/errors.php`):

```php
// lang/en/errors.php
return [
    'checkout' => [
        'out_of_stock' => 'We are sorry, but this item just went out of stock!',
    ],
];
```

Then, attach the attribute to your exception, pointing to that translation key:

```php
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;

#[TranslatedMessage('errors.checkout.out_of_stock')]
class ItemOutOfStockException extends \Exception
{
    public function __construct(string $internalMessage = "Inventory count mismatch in DB")
    {
        // The internal message is what gets logged to Sentry or your log files
        parent::__construct($internalMessage);
    }
}
```

### What Happens Behind the Scenes?

If this exception is thrown during an **API Request**, the `ApiRenderer` will return (with status 500, since there is no `#[HttpCode]`):
```json
{
    "message": "We are sorry, but this item just went out of stock!",
    "errors": [],
    "code": "HTTP_500",
    "error_id": "01H2X6K9AB1Y4M8PQR7VWXYZ09"
}
```

If it's thrown during a **Filament Request**, the `FilamentRenderer` will pop up a red Toast Notification saying:
> "We are sorry, but this item just went out of stock!"

Meanwhile, your `LogReporter` or Sentry will still receive the raw, developer-friendly message: `"Inventory count mismatch in DB"`.

This completely separates what the **developer** sees from what the **user** sees, keeping your UI clean and your logs informative.

---


---
