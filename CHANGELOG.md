# Changelog

All notable changes to laravel-deja are listed here. The project follows [Semantic Versioning](https://semver.org).

## 1.2.1 (2026-12-14)

* A browser form without a key now reads that it must carry the `@deja` directive, instead of a message naming the `Idempotency-Key` header that forms never send.
* README: Laravel ships no error page for `400`, `409` and `422`, so add your own; a `ValidationException` you throw yourself also releases the key, so validate before any side effect.
* Upgrading from 1.1 below: a config published with 1.1 still holds `'browser_wait' => 5`.

## 1.2.0 (2026-12-14)

### Added

* A browser navigation, a request that asks for `text/html` and does not expect JSON, gets the error page of the app (`resources/views/errors/409.blade.php` and friends) instead of an `application/problem+json` document. API and JavaScript clients keep the documents.

### Fixed

* 1.1.0 released the key of any redirect flashing an error bag, so a route that charged a card, then redirected back with `withErrors()`, ran again with the same key. Only a response Laravel rendered from a `ValidationException` releases the key now. Other redirects are stored, and their error bags are flashed again on replay.
* `browser_wait` held a PHP worker for up to five seconds per waiting browser, and applied even to apps that had published their config. It is now off by default, and its polls start at 100 ms and double up to one second.

### Changed

* `browser_wait` defaults to `null`: a key in progress answers `409` at once.
* A JSON `422` validation error is released with `ReleaseReason::Validation` instead of `Status`.
* `ProblemJsonRenderer` takes the exception handler, and its `render()` returns a `Response`.

### Upgrading from 1.1

* A config published with 1.1 holds `'browser_wait' => 5`, which keeps the wait: set it to `null` for the new default, or to a shorter wait such as `2`.
* A config published with 1.0 has no `browser_wait`, so the new default applies. To keep the wait on double clicks, add `'browser_wait' => 2` (or another number of seconds).
* Browsers now get HTML error pages. Add `resources/views/errors/409.blade.php` (and `400`, `422`) to style them; without them, Laravel shows its default page, as for `abort(409)`.

### Upgrading from 1.0

* Republish the translations with `php artisan vendor:publish --tag=deja-translations --force`, or copy the new `key_in_progress.detail` line by hand if you changed them: published translations still say "Retry in 1 seconds".
* Before deploying, check that routes using the `token` scope have `auth:sanctum` or `auth:api`, or set `deja.scopes.token.guard`. Without them, a request with a bearer token now throws `InvalidConfiguration`.
* Then follow the steps from 1.1.

## 1.1.0 (2026-12-14)

### Added

* `browser_wait` config option (5 seconds by default). On a double click, the second submission often arrives while the first one still runs. A request that accepts HTML now waits for the first one, then gets its response replayed (such as the redirect of the form), instead of a `409` problem document. API clients still get the `409` with `Retry-After` at once. Set it to `null` to keep the old behaviour.

### Fixed

* A failed validation on a web route, a redirect back with flashed errors, was stored as a `302`. The fixed form sent with the same key then got `422`, and a replay lost the error messages. Such redirects now release the key.
* Without `auth:sanctum`, the `token` scope read the default session guard, found no token and silently fell back to the user or IP address scope, so two tokens behind one IP address could share responses. A request with a bearer token reaching a session guard now throws `InvalidConfiguration`.
* `IdempotencyStoreContract` no longer requires 40 character owner tokens: it checks that they are never empty and never given twice.
* "Retry in 1 seconds" now reads "Retry in 1 second", in English and French.
* README fixes: `Retry-After` is the time left on the lease, the attribute accepts `only` and `except`, uploaded files are fingerprinted with their name, type and size, `once()` has already run its callback when it throws `UnreplayableValue`, and the cache driver needs a dedicated `cache_store` to survive `cache:clear`.

### Changed

* `ReleaseReason` has a new `Validation` case. Update any exhaustive `match` on it.
* Routes using the `token` scope without a token guard now throw `InvalidConfiguration` for requests with a bearer token. Add `auth:sanctum` (or `auth:api`) to the route, or set `deja.scopes.token.guard`.
* `Coordinator::run()` has a new optional `announceBusy` argument.

## 1.0.2 (2026-12-14)

* Add the Packagist, tests, downloads and licence badges to the README.

## 1.0.1 (2026-12-14)

* README fixes.

## 1.0.0 (2026-12-14)

### Added

* `Deja::once($key, $callback)` runs a block of code once per key and replays its JSON value. A key running elsewhere throws `OnceInProgress`; a value JSON cannot hold throws `UnreplayableValue`.
* `IdempotentJob` job middleware: a finished key deletes the job, a running key puts it back on the queue, and a job that throws, fails or releases itself releases the key.
* `Http::idempotent()` sends a UUID v7 idempotency key with outgoing requests, kept across `retry()`.
* `Idempotent::webhook(header: ..., input: ...)` protects webhook routes with the event id of the provider.
* `keyHeader` and `keyInput` route options read the key from another header or body field.
* `Deja::extend()` adds store drivers, and `IdempotencyStoreContract` lets driver authors test them against the state machine.
* README in English and French, CONTRIBUTING and SECURITY.

### Changed

* `ReleaseReason` has a new `JobUnfinished` case. Update any exhaustive `match` on it.
* `Problem` has a new optional `detail` argument naming the translation line of the detail; the missing key error names the body field when the key lives there.

## 0.5.0 (2026-12-14)

### Added

* Redis driver built on atomic Lua scripts, with a sorted set index to list and prune keys.
* `token` and `tenant` scopes.
* `Only` and `Except` fingerprint filters in dot notation, and `withHeaders` to fingerprint request headers.
* Stored responses are limited by `max_body_bytes`, compressed over `compress_over_bytes`, and can replay cookies (`replay_cookies`) and flashed session data (`replay_flash`).
* `deja:list`, `deja:forget` and `deja:prune` commands, and the `KeysForgotten` event.
* `Deja::fake()` with `assertReplayed`, `assertStored`, `assertNotStored` and `assertConflict`.
* French translations.

### Changed

* `IdempotencyStore` has a new `forgetWhere(KeyFilter $filter): int` method, and `list()` returns live keys only.
* Migrations are dated and published one by one, in order.
* A new migration adds the `meta` column to `deja_keys`.

### Upgrading from 0.1

0.1 published its migration as `create_deja_keys_table.php`, without a date. Publishing the 0.5 migrations adds a dated copy of it next to the column migration:

1. Run `php artisan vendor:publish --tag=deja-migrations`.
2. Delete the newly published `*_create_deja_keys_table.php` that starts with a date. Keep your existing `create_deja_keys_table.php`: it already ran.
3. Run `php artisan migrate` to add the `meta` column.

Custom stores must implement `forgetWhere()`.

## 0.1.0 (2026-12-14)

First release.

* `Idempotent` middleware with route options that survive `route:cache`, the `deja` alias, and the `Idempotent` attribute on Laravel 13.
* Database and cache stores with atomic claims and leases that expire and can be taken over.
* Keys hashed from the scope, method, host, path and client key.
* `user`, `ip` and `global` scopes, and named scopes registered with `Deja::scope()`.
* Request fingerprints, with a `422` for a reused key with another payload and a `409` with `Retry-After` for a key still running.
* Status rules for stored responses, `application/problem+json` errors and the `@deja` Blade directive.
* Lifecycle events.
