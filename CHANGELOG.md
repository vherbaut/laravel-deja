# Changelog

All notable changes to laravel-deja are listed here. The project follows [Semantic Versioning](https://semver.org).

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
