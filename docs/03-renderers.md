# Renderers

## 🎨 Context Detectors & Renderers

The package uses a Strategy Pipeline to automatically identify the request type and return the correct format so your frontend SPAs don't break on a 500 error.

### 🛡️ Filament Panels
- **`FilamentDetector`**: Matches requests inside the path of the active Filament panel (`\Filament\Facades\Filament::getCurrentPanel()`).
- **`FilamentRenderer`**: For AJAX/Livewire requests it sends a native Filament `Notification` (title = the public message, `danger()`) and returns the JSON error payload. For full-page requests it returns `null` so Laravel renders the error page, without a notification (it would show up on the next page). A `filament_handler` replaces the notification and is called for both kinds of request.

> [!NOTE]
> Filament pages are Livewire components, and `LivewireDetector` comes before `FilamentDetector` in the default `contexts` order. Exceptions thrown inside Livewire **actions** are handled by the Livewire hook (see below), which also shows the Filament notification when the component runs on a page of a panel (the panel's path, compared with the page the component is on).

### ⚡ Livewire
- **`LivewireDetector`**: Matches requests carrying the `X-Livewire` header. Implements `InteractiveContextDetector`, which tells the `ErrorManager` to keep control even in debug mode (instead of yielding to Ignition).
- **`LivewireRenderer`**: Returns the JSON error payload (`message`, `errors`, `code`, `error_id`) with the right status, preventing full-page HTML crash dumps from destroying Livewire component state. With the default `livewire_mode => 'hook'`, exceptions thrown inside component **actions** are handled earlier by the Livewire hook (see the Livewire section below); the renderer handles the rest (mount, hydrate, render).

### ⚛️ Inertia.js (Vue/React/Svelte)
- **`InertiaDetector`**: Matches requests carrying the `X-Inertia` header. Implements `InteractiveContextDetector`, which tells the `ErrorManager` to keep control even in debug mode (instead of yielding to Ignition).
- **`InertiaRenderer`**: Depending on your `inertia_mode` config (`page` by default, or `flash`), it either renders a dedicated error component via `Inertia::render()` or redirects back with error data in session flash via `back()->with('error', $payload)`. In `flash` mode it renders the error page instead when the redirect would loop (a failing `GET` whose previous URL is itself) or cannot carry the flash (no session). `'redirect'` is an alias for `'page'`; `'respond'` is a deprecated alias for `'page'`.

### 🔌 API Requests
- **`ApiDetector`**: Matches requests where `expectsJson()` is true, paths under one of the `api_prefixes` (default `api/*`), or whatever your `LaravelErrors::renderJsonWhen()` callbacks decide.
- **`ApiRenderer`**: Returns `{ "message", "errors": [], "code", "error_id" }` by default. Set `problem_details.enabled` to `true` for the **RFC 9457 Problem Details** format (`application/problem+json`), or set `json_formatter` to build your own payload.

### 🌐 Standard Web Requests
- **`WebDetector`**: The fallback detector that always returns `true` if no other context matched.
- **`WebRenderer`**: Resolves views in priority order: first `errors.{$status}` (application published views), then `errors::{$status}` (Laravel standard error views) and `laravel-errors::error` (packaged template), in that order unless `web_renderer.prefer_laravel_views` is `false`. If none exist, returns `null` to let Laravel handle it natively. The renderer registers Laravel's `errors::` view namespace itself when nothing has yet (Laravel only does it later, while rendering an HTTP exception), so the order holds from the first error of a process. Like Laravel, it passes `$exception` (an `HttpException` carrying the **public** message, with your exception as its previous) and `$errors` to `errors.{status}` and `errors::{status}` views, so Laravel's `errors::403` page and pages published from it work.

---


---

## 🌐 Web Renderer Example

The `WebRenderer` resolves Blade templates using an orderly fallback chain:
1. **Application views**: `resources/views/errors/{status}.blade.php` (e.g. `errors.404`)
2. **Laravel error views**: `errors::{status}`, then `errors::4xx` / `errors::5xx` (your generic pages in `resources/views/errors/`), in the same order as Laravel's own handler
3. **Package fallback view**: `laravel-errors::error` (shipped with the package)
4. **Laravel core fallback**: returns `null` if none exist, allowing Laravel's native handler to render its default page.

Steps 2 and 3 swap when you prefer the package page over Laravel's default error views:

```php
// config/errors.php
'web_renderer' => ['prefer_laravel_views' => false],   // laravel-errors::error before errors::{status} and errors::4xx/5xx
```

To customise the package page, publish it and edit `resources/views/vendor/laravel-errors/error.blade.php`:

```bash
php artisan vendor:publish --tag="laravel-errors-views"
```

The view receives `$status`, `$message` (already safe to print with `{{ $message }}`), `$error_id` and, in debug mode, `$context`.

> [!NOTE]
> Earlier versions published the view to `resources/views/vendor/errors`. A customised `error.blade.php` there is still used, as long as `resources/views/vendor/laravel-errors` does not exist.

For example, if you define a custom exception with a 404 HTTP code:

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;

#[HttpCode(404)]
class ProductNotFoundException extends \Exception {}
```

When this exception is thrown in a standard web request, the package detects the `Web` context, reads the `#[HttpCode(404)]` attribute, and automatically resolves `resources/views/errors/404.blade.php` with payload data (`status`, `message`, `code`, `error_id`, and sanitized context in debug mode):

You just need to create the Blade file:

```blade
{{-- resources/views/errors/404.blade.php --}}
@extends('layouts.app')

@section('content')
    <div class="container text-center">
        <h1>404 - Not Found</h1>
        <p>Sorry, we couldn't find the product you're looking for!</p>
    </div>
@endsection
```

---


---

## 📡 API Renderer Example

When an exception is thrown during an API request (a request that expects JSON, or an `api/*` route), the `ApiRenderer` automatically takes over.

For example, using a custom exception:

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;

#[HttpCode(422)]
#[TranslatedMessage('errors.subscription.expired')]
class SubscriptionExpiredException extends \Exception {}
```

If a client makes a JSON request and this exception is thrown, they receive a `422` response:

```json
{
    "message": "Your subscription has expired. Please renew to continue.",
    "errors": [],
    "code": "HTTP_422",
    "error_id": "01H2X6K9AB1Y4M8PQR7VWXYZ09"
}
```

`code` is the `#[ErrorCode]` when the class has one, otherwise `HTTP_{status}`. The `error_id` is a ULID injected automatically by `ErrorIdentity`, making it incredibly easy to find this exact failure in your logs.

### RFC 9457 Problem Details

Enable Problem Details in `config/errors.php`:

```php
'problem_details' => [
    'enabled'        => true,
    'legacy_message' => true,   // keep the `message` key next to the RFC fields
],
```

The same exception then returns `application/problem+json`:

```json
{
    "type": "about:blank",
    "title": "Unprocessable Content",
    "status": 422,
    "detail": "Your subscription has expired. Please renew to continue.",
    "instance": "/api/billing/checkout",
    "code": "HTTP_422",
    "error_id": "01H2X6K9AB1Y4M8PQR7VWXYZ09",
    "message": "Your subscription has expired. Please renew to continue."
}
```

With an `#[ErrorCode('SUBSCRIPTION_EXPIRED')]`, `type` becomes `{type_base_url}/subscription-expired` (default base: `APP_URL/errors`) and `title` becomes `Subscription Expired`, unless the attribute sets them.

### Customizing the API Response Format

If your frontend expects a different JSON structure, point `json_formatter` at an invokable class (or a Closure, if you do not cache your config). It receives the exception and the request and returns the array to send; the status code is still taken from the exception:

```php
// config/errors.php
'json_formatter' => \App\Errors\ApiErrorFormatter::class,
```

```php
namespace App\Errors;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Throwable;

final class ApiErrorFormatter
{
    public function __invoke(Throwable $e, Request $request): array
    {
        $status = ExceptionInspector::httpCode($e);

        return [
            'success' => false,
            'error'   => MessageResolver::public($e, $status, config('errors')),   // never leaks internal messages
            'code'    => ExceptionInspector::errorCode($e),
            'meta'    => ExceptionInspector::sanitizedContext($e),
        ];
    }
}
```

`json_formatter` takes precedence over `problem_details`.

---


---

## ⚡ Livewire Renderer Example

A common pain point in Livewire development is that a backend `500 Server Error` often results in a full HTML stack trace being injected directly into your component's DOM, breaking the page entirely.

The package handles Livewire in one of two modes (`livewire_mode` in `config/errors.php`):

- **`'hook'` (default)**: a Livewire component hook catches exceptions thrown inside component **actions** (button clicks, form submits). It reports the exception, dispatches a `laravel-errors:error` browser event with `status`, `message`, `errorId` and `code`, shows a Filament notification when the component runs on a page of a Filament panel, and stops the exception so the component keeps its state. Exceptions during mount, hydrate or render, pass-through exceptions, and everything in debug mode (when `respect_debug_mode` is on) continue to Laravel's handler, where the `LivewireRenderer` returns the JSON payload.
- **`'json'`**: every exception in a request with the `X-Livewire` header goes to the `LivewireRenderer`, which returns the JSON payload.

### Basic Usage

You don't need to change anything in your components. If you throw a decorated exception inside a Livewire action:

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Livewire\Component;

#[HttpCode(402)]
#[TranslatedMessage('checkout.insufficient_funds')]
class InsufficientFundsException extends \RuntimeException {}

class CheckoutForm extends Component
{
    public function processPayment()
    {
        // ... payment fails
        throw new InsufficientFundsException();
    }
}
```

Listen for the event anywhere on the page to show a toast:

```js
document.addEventListener('laravel-errors:error', (event) => {
    const { status, message, errorId } = event.detail;
    showToast(`${message} (ref: ${errorId})`);
});
```

### Customizing the Livewire Renderer

To run your own code whenever the `LivewireRenderer` handles an exception, set `livewire_handler` to an invokable class (or a Closure, if you do not cache your config). It receives the exception and the request; the JSON response is still returned afterwards:

```php
// config/errors.php
'livewire_handler' => \App\Errors\LivewireErrorHandler::class,
```

```php
namespace App\Errors;

use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Throwable;

final class LivewireErrorHandler
{
    public function __invoke(Throwable $e, Request $request): void
    {
        $message = MessageResolver::public($e, ExceptionInspector::httpCode($e), config('errors'));

        // Flash the error to the session so a global Toast component can display it
        session()->flash('error', $message);
    }
}
```

---


---

## 🛡️ Filament Renderer Example

In a Filament Admin panel, an unhandled exception usually results in an ugly modal containing a full Ignition stack trace, or worse, a broken UI state.

Filament actions run inside Livewire components, so with the default `livewire_mode => 'hook'` the Livewire hook handles them and, because a panel is active, also sends Filament's native notification. Other requests inside your panel paths are matched by the `FilamentDetector` and handled by the `FilamentRenderer`.

### Basic Usage

You can throw a decorated exception directly inside a Filament Action, Resource, or Page:

```php
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Filament\Actions\Action;

#[TranslatedMessage('invoices.creation_failed')]
class InvoiceCreationFailedException extends \RuntimeException {}

class CreateInvoiceAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->action(function () {
            // ... invoice creation fails
            throw new InvoiceCreationFailedException();
        });
    }
}
```

The package then executes:
```php
\Filament\Notifications\Notification::make()
    ->title('The translated invoice creation failed message')
    ->danger()
    ->send();
```
The user simply sees a red notification in the corner of their screen!

### Customizing the Filament Renderer

To replace the default notification sent by the `FilamentRenderer`, set `filament_handler` to an invokable class (or a Closure, if you do not cache your config). It receives the exception and the request, for full-page requests too (check `$request->hasHeader('X-Livewire')` if it flashes something), and the default notification is then skipped:

```php
// config/errors.php
'filament_handler' => \App\Errors\FilamentErrorHandler::class,
```

```php
namespace App\Errors;

use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Isaidgitmenow\LaravelErrors\Support\MessageResolver;
use Throwable;

final class FilamentErrorHandler
{
    public function __invoke(Throwable $e, Request $request): void
    {
        Notification::make()
            ->title('Oops! Something went wrong.')
            ->body(MessageResolver::public($e, ExceptionInspector::httpCode($e), config('errors')))
            ->warning()          // Make it a warning instead of danger
            ->duration(10000)    // Stay on screen longer
            ->send();
    }
}
```

---


---

## ⚛️ Inertia.js Renderer Example

Inertia.js applications (Vue, React, Svelte) expect a specific JSON payload or page response to update their client-side router. A raw Laravel 500 HTML error page will break an Inertia request and force a hard reload or show a blank screen.

The `InertiaDetector` catches requests containing the `X-Inertia` header. The `InertiaRenderer` then handles the exception using the configured `inertia_mode` in `config/errors.php`:

### Mode 1: `page` (Default)

In this mode, when an exception occurs, the renderer executes `Inertia::render($component, $payload)` and sets the HTTP status code (e.g., 404, 403, 500). This renders your dedicated frontend error page inside the Inertia SPA lifecycle without tearing down client state.

```php
// config/errors.php
'inertia_mode'            => 'page',
'inertia_error_component' => 'ErrorPage', // Vue / React / Svelte component name
```

The error component receives the payload as props:
- `status` (int)
- `message` (string, public or translated message)
- `code` (string, error code or fallback `HTTP_{status}`)
- `error_id` (string, ULID for tracking)

```vue
<!-- resources/js/Pages/ErrorPage.vue -->
<script setup>
defineProps({
  status: Number,
  message: String,
  code: String,
  error_id: String,
})
</script>

<template>
  <div class="error-container">
    <h1>Error {{ status }} ({{ code }})</h1>
    <p>{{ message }}</p>
    <small v-if="error_id">Reference: {{ error_id }}</small>
  </div>
</template>
```

> **Note:** `'redirect'` is also accepted as a backwards-compatible alias for `'page'`.

### Mode 2: `flash` (Redirect Back with Flash Data)

In this mode, the renderer redirects back with a standard 302 redirect (`back()->with('error', $payload)`), preserving the user's form inputs.

It falls back to `page` mode (rendering `inertia_error_component` with the error status) instead of redirecting when:

- the request is a `GET` and "back" is the failing URL itself (for example a direct visit with no referer), which would redirect in a loop. URLs are compared by path and normalized query string, ignoring scheme, host, a trailing slash and the order of query parameters;
- the redirect cannot flash data (no session on the route).

```php
// config/errors.php
'inertia_mode' => 'flash',
```

The error payload is placed into session flash under the `'error'` key. In your Inertia middleware (`HandleInertiaRequests`), if you share session flash data:

```php
// app/Http/Middleware/HandleInertiaRequests.php
public function share(Request $request): array
{
    return [
        ...parent::share($request),
        'flash' => [
            'error' => fn () => $request->session()->get('error'),
        ],
    ];
}
```

You can then display an inline notification or toast in your layout without leaving the current view:

```vue
<!-- Layout.vue -->
<template>
  <div v-if="$page.props.flash?.error" class="bg-red-500 text-white p-4">
    {{ $page.props.flash.error.message }}
  </div>
  <slot />
</template>
```

> [!WARNING]
> The obsolete `'props'` mode (`Inertia::share()`) was removed in version 2.0 because global shared props do not survive HTTP redirects reliably. Setting `inertia_mode => 'props'` explicitly throws an `InvalidConfigurationException` at application boot.

> [!NOTE]
> `inertia_mode => 'respond'` was accepted in earlier versions but never implemented. It now behaves exactly like `'page'` and triggers an `E_USER_DEPRECATED` notice (logged to Laravel's `deprecations` channel). Switch to `'page'` or `'flash'`. Any other unknown value throws an `InvalidConfigurationException` at boot.

---


---
