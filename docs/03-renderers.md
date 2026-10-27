# Renderers

## 🎨 Context Detectors & Renderers

The package uses a Strategy Pipeline to automatically identify the request type and return the correct format so your frontend SPAs don't break on a 500 error.

### 🛡️ Filament Panels
- **`FilamentDetector`**: Matches requests by checking if there is an active Filament panel running (`\Filament\Facades\Filament::getCurrentPanel() !== null`). This works flawlessly regardless of your custom routing structure!
- **`FilamentRenderer`**: Executes a native Filament `Notification::make()->send()` to trigger a native error Toast Notification inside the Filament UI without breaking the panel. It then returns a standard JSON response to gracefully conclude the Livewire lifecycle.

### ⚡ Livewire
- **`LivewireDetector`**: Matches requests carrying the `X-Livewire` header. Implements `InteractiveContextDetector`, which tells the `ErrorManager` to keep control even in debug mode (instead of yielding to Ignition).
- **`LivewireRenderer`**: Returns a structured JSON response containing the error message. Livewire parses this natively, preventing full-page HTML crash dumps from destroying Livewire component state.

### ⚛️ Inertia.js (Vue/React/Svelte)
- **`InertiaDetector`**: Matches requests carrying the `X-Inertia` header. Implements `InteractiveContextDetector`, which tells the `ErrorManager` to keep control even in debug mode (instead of yielding to Ignition).
- **`InertiaRenderer`**: Depending on your `inertia_mode` config (`page` by default, or `flash`), it either renders a dedicated error component via `Inertia::render()` or redirects back with error data in session flash via `back()->with('error', $payload)`.

### 🔌 API Requests
- **`ApiDetector`**: Matches requests calling `wantsJson()` or paths matching `api/*`.
- **`ApiRenderer`**: By default, it natively implements the **RFC 9457 Problem Details** standard for HTTP APIs (`application/problem+json`). The payload automatically includes `title`, `status`, `type`, `error_id`, and `instance`. You can completely customize this structure using the `HandlerSlots` registry if your frontend requires a different format.

### 🌐 Standard Web Requests
- **`WebDetector`**: The fallback detector that always returns `true` if no other context matched.
- **`WebRenderer`**: Resolves views in priority order: first `errors.{$status}` (application published views), then `errors::{$status}` (Laravel standard error views), then `laravel-errors::error` (packaged template). If none exist, returns `null` to let Laravel handle it natively.

---


---

## 🌐 Web Renderer Example

The `WebRenderer` resolves Blade templates using an orderly fallback chain:
1. **Application views**: `resources/views/errors/{status}.blade.php` (e.g. `errors.404`)
2. **Laravel vendor views**: `errors::{status}` (registered by Laravel's error view paths)
3. **Package fallback view**: `laravel-errors::error` (shipped with the package)
4. **Laravel core fallback**: returns `null` if none exist, allowing Laravel's native handler to render its default page.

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

When an exception is thrown during an API request (detected via `wantsJson()` or an `api/*` route), the `ApiRenderer` automatically takes over and formats the response according to the **RFC 9457 Problem Details** standard.

For example, using a custom exception:

```php
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;

#[HttpCode(422)]
#[TranslatedMessage('errors.subscription.expired')]
class SubscriptionExpiredException extends \Exception {}
```

If a client makes a JSON request and this exception is thrown, they will receive a clean `422 Unprocessable Entity` response with the `application/problem+json` content type:

```json
{
    "title": "SubscriptionExpiredException",
    "status": 422,
    "type": "https://httpstatuses.com/422",
    "detail": "Your subscription has expired. Please renew to continue.",
    "error_id": "01H2X6K9AB1Y4M8PQR7VWXYZ09",
    "instance": "/api/billing/checkout"
}
```

The `error_id` is a ULID injected automatically by `ErrorIdentity`, making it incredibly easy to find this exact failure in your logs.

### Customizing the API Response Format

If your frontend expects a different JSON structure (e.g., standard `{ "message": "...", "errors": [] }`), you can completely customize the payload globally by registering a closure in your AppServiceProvider using the `HandlerSlots` instance:

```php
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Illuminate\Http\Request;

public function boot()
{
    app(HandlerSlots::class)->onRenderJson(function (Request $request, \Throwable $e) {
        return [
            'success' => false,
            'error_type' => class_basename($e),
            'developer_message' => $e->getMessage(),
            // You can even extract specific attributes
            'meta' => \Isaidgitmenow\LaravelErrors\ExceptionInspector::context($e),
        ];
    });
}
```

---


---

## ⚡ Livewire Renderer Example

A common pain point in Livewire development is that a backend `500 Server Error` often results in a full HTML stack trace being injected directly into your component's DOM, breaking the page entirely.

The `LivewireDetector` intercepts requests containing the `X-Livewire` header. When an exception occurs, the `LivewireRenderer` takes over and formats the error safely so Livewire doesn't crash.

### Basic Usage

You don't need to change anything in your components. If you throw a decorated exception inside a Livewire method:

```php
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Livewire\Component;

class CheckoutForm extends Component
{
    public function processPayment()
    {
        // ... payment fails
        
        // This exception is caught by the LivewireRenderer
        throw new #[TranslatedMessage('checkout.insufficient_funds')] \Exception();
    }
}
```

The package catches the error and returns a clean JSON response containing the message, preserving the interactive state of the rest of the page.

### Customizing the Livewire Handler

You might want to trigger a frontend notification (like a Toast or a SweetAlert) when an error occurs during a Livewire request, rather than just returning a response. You can configure a global closure by registering it with `HandlerSlots`:

```php
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;

public function boot()
{
    app(HandlerSlots::class)->onRenderLivewire(function (Request $request, \Throwable $e) {
        $message = ExceptionInspector::translatedMessage($e) ?? $e->getMessage();
        
        // Flash the error to the session so a global Toast component can display it
        session()->flash('error', $message);
    });
}
```

---


---

## 🛡️ Filament Renderer Example

In a Filament Admin panel, an unhandled exception usually results in an ugly modal containing a full Ignition stack trace, or worse, a broken UI state. 

The `FilamentDetector` automatically intercepts requests made inside your Filament paths. The `FilamentRenderer` then dynamically uses Filament's native Notification system to display the error, keeping your admin panel beautiful and interactive.

### Basic Usage

You can throw a decorated exception directly inside a Filament Action, Resource, or Page:

```php
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Filament\Actions\Action;

class CreateInvoiceAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->action(function () {
            // ... invoice creation fails
            
            throw new #[TranslatedMessage('invoices.creation_failed')] \RuntimeException();
        });
    }
}
```

The `FilamentRenderer` catches this exception and natively executes:
```php
\Filament\Notifications\Notification::make()
    ->title(__('Error'))
    ->body('The translated invoice creation failed message')
    ->danger()
    ->send();
```
The user simply sees a red Toast Notification in the corner of their screen!

### Customizing the Filament Handler

If you want to customize how the notification looks, or if you want to perform other actions when an error occurs in Filament, you can define a handler via `HandlerSlots`:

```php
use Isaidgitmenow\LaravelErrors\Support\HandlerSlots;
use Illuminate\Http\Request;
use Isaidgitmenow\LaravelErrors\ExceptionInspector;
use Filament\Notifications\Notification;

public function boot()
{
    app(HandlerSlots::class)->onRenderFilament(function (Request $request, \Throwable $e) {
        $message = ExceptionInspector::translatedMessage($e) ?? $e->getMessage();
        
        Notification::make()
            ->title('Oops! Something went wrong.')
            ->body($message)
            ->warning() // Make it a warning instead of danger
            ->duration(10000) // Stay on screen longer
            ->send();
    });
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

In this mode, the renderer redirects back with a standard 302 redirect (`back()->with('error', $payload)`), preserving the user's form inputs:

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

---


---
