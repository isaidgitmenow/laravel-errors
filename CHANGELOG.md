# Changelog

All notable changes to `isaidgitmenow/laravel-errors` are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

This release changes many behaviours that did not match the documentation. The full list, with what to check in your app, is in the **Upgrading** section of the [README](README.md). The highlights:

### Breaking

- `make:error` and `ddd:error`: `--env` is renamed to `--report-env`. `--env` is the global Artisan option, so Laravel read it at bootstrap and ran the generator under that `APP_ENV` (and `.env.{env}`). Passing `--env` together with `--report` now prints a warning.
- Attribute cache format `2.3.0`: re-run `php artisan errors:cache` (or `optimize`) on deploy. Production HTTP requests, Octane and workers refuse to boot with a stale `bootstrap/cache/errors.php`.
- Class attributes are inherited by subclasses. The closest class wins.
- In an exception chain, the thrown exception's attributes win. Only `pass_through_chain_wrappers` (default `ViewException`) pass a cause's attributes through.
- `LogReporter` only handles `#[ReportTo]` exceptions.
- The package view moved to the `laravel-errors::` namespace. A view customised in `resources/views/vendor/errors` keeps working.
- The `map_http_code` wrapper extends `\Exception` instead of `\RuntimeException`. It no longer wraps `pass_through` exceptions.

### Removed

- `HandlerSlots::RENDERED_HEADER`. The package now tracks the responses it rendered internally (`HandlerSlots::markRendered()`).
- `AttributeScanner::latestMtime()`, replaced by `AttributeScanner::fingerprint()`.
- The lookup of `laravel-errors::http.{status}` translations, which the package never shipped.

### Deprecated

- `inertia_mode => 'respond'`. It behaves like `'page'`.

### Fixed

- The internal `X-Laravel-Errors-Rendered` header no longer reaches clients when the app registers `$exceptions->respond()` after `ErrorHandler::handle()`. Use `LaravelErrors::respond()` to keep the `error_id` and `Retry-After` on those responses.
- A `#[TranslatedMessage]` whose translation throws (for example with an array parameter) keeps `#[HttpCode]`. Before, the exception became a generic 500.
- `errors:cache` writes the cache file atomically.
- Outside production, deleting, renaming or copying an exception file invalidates the memoized attribute scan.
- `#[DontReport]`, `#[Audit]`, `#[LogAs]`, `#[RateLimit]` and the Handler hooks are applied consistently with `map_http_code`, on Laravel 11, 12 and 13. See the Upgrading list for every case.

## [1.0.0] - 2026-06-22

- First stable release.

[Unreleased]: https://github.com/isaidgitmenow/laravel-errors/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/isaidgitmenow/laravel-errors/releases/tag/v1.0.0
