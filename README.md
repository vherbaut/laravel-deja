# laravel-deja

> **[Lire en français](README.fr.md)**

[![Latest Version on Packagist](https://img.shields.io/packagist/v/vherbaut/laravel-deja.svg?style=flat-square)](https://packagist.org/packages/vherbaut/laravel-deja)
[![Tests](https://img.shields.io/github/actions/workflow/status/vherbaut/laravel-deja/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/vherbaut/laravel-deja/actions/workflows/tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/vherbaut/laravel-deja.svg?style=flat-square)](https://packagist.org/packages/vherbaut/laravel-deja)
[![License](https://img.shields.io/packagist/l/vherbaut/laravel-deja.svg?style=flat-square)](LICENSE)

Idempotency for Laravel. A request, a queued job or a block of code carrying the same key runs once, and every repeat gets the first result back.

```php
Route::post('/payments', StorePaymentController::class)
    ->middleware(Idempotent::using());
```

## Contents

* [Why idempotency](#why-idempotency)
* [What laravel-deja brings](#what-laravel-deja-brings)
* [Installation](#installation)
* [Use cases](#use-cases)
* [How it works](#how-it-works)
* [Protecting routes](#protecting-routes)
* [The #[Idempotent] attribute](#the-idempotent-attribute)
* [Forms and the @deja directive](#forms-and-the-deja-directive)
* [Scopes](#scopes)
* [Fingerprints](#fingerprints)
* [What gets stored](#what-gets-stored)
* [Stores](#stores)
* [Beyond HTTP](#beyond-http)
* [Testing](#testing)
* [Commands](#commands)
* [Events](#events)
* [Errors](#errors)
* [Error types](#error-types)
* [Extending](#extending)
* [Configuration reference](#configuration-reference)
* [Security notes](#security-notes)
* [Upgrading](#upgrading)
* [Licence](#licence)

## Why idempotency

Networks fail in the middle of things. A mobile app sends "pay 50 EUR", the connection drops before the answer comes back, and the app cannot know whether the payment went through. Retrying may charge the customer twice. Not retrying may lose the order.

The same question comes back everywhere:

* a user double clicks the "Place order" button;
* a load balancer or a proxy retries a request that was slow to answer;
* Stripe, GitHub or Shopify deliver the same webhook again because your server answered late;
* a queue delivers the same job twice, because queues promise "at least once", never "exactly once";
* your own code calls a payment provider with `retry(3)` and the first try timed out after the charge was made.

Idempotency makes the retry safe. The client sends a unique key with the operation, usually in an `Idempotency-Key` header, and the server promises that one key has one effect. A repeat gets the first answer back instead of running the operation again. Stripe, Adyen and the IETF `Idempotency-Key` draft all work this way.

## What laravel-deja brings

laravel-deja keeps that promise for a whole Laravel application, with one core shared by routes, forms, jobs, webhooks, outgoing calls and plain code.

* **One execution per key, even under concurrency.** A key is claimed atomically before the work starts: a unique insert on the database, a Lua script on Redis, an atomic `add` on the cache. Two concurrent requests with the same key never both run. The test suite checks this with real processes racing on MySQL, PostgreSQL, SQLite, Redis and cache stores.
* **Keys never leak across routes or clients.** The stored key is a SHA256 of the scope, the HTTP method, the host, the real path and the client key. `PATCH /orders/1` and `PATCH /orders/2` with the same client key are two different keys.
* **A changed payload is refused.** Every claim records a fingerprint of the request. The same key with another payload answers `422`, never a replay of an unrelated response.
* **A request still running answers `409`** with a `Retry-After` header, instead of running twice.
* **Failures can be retried.** Server errors, exceptions and responses that cannot be stored release the key, so the client retries with the same key. A validation error is not stored either, as a `422` for API clients or as the redirect of a web form: the client fixes the payload and sends it again with the same key.
* **A crashed request does not lock its key forever.** A claim is a lease. Once it expires, another request takes the key over, and the first owner can no longer write its result.
* **Durable stores.** Keys live in a dedicated table by default, so `cache:clear` never wipes your guarantees. Redis and cache drivers are available, and you can add your own.
* **Built for production and tests.** Events for monitoring, `deja:list`, `deja:forget` and `deja:prune` commands, `application/problem+json` errors in English and French, and `Deja::fake()` with assertions.

Requires PHP 8.2 or later and Laravel 11, 12 or 13.

## Installation

```bash
composer require vherbaut/laravel-deja
php artisan vendor:publish --tag=deja-config
php artisan vendor:publish --tag=deja-migrations
php artisan migrate
```

The database driver is the default. The migrations create the `deja_keys` table. Translations can be published with `--tag=deja-translations`.

## Use cases

### A payment API called from a mobile app

The app generates a UUID when the user taps "Pay" and sends it with every attempt of that payment.

```php
Route::post('/api/payments', StorePaymentController::class)
    ->middleware(['auth:sanctum', Idempotent::using(scope: 'token', format: 'uuid', ttl: 86400)]);
```

What happens:

1. The first request charges the card and answers `201`. The response is stored for a day.
2. The connection dropped, so the app retries with the same key. It gets the stored `201` with `Idempotency-Replayed: true`. The card is charged once.
3. If the retry arrives while the first request is still charging, it gets `409` with a `Retry-After` header, and the app waits before trying again.
4. If a bug in the app reuses the key for another amount, the request gets `422` instead of somebody else's receipt.

The `token` scope keeps keys of two API tokens apart, so two devices of one user never share responses. It reads the token through the guard that authenticated the request, so keep `auth:sanctum` (or `auth:api` for Passport) on the route, or set `scopes.token.guard`.

### A checkout form submitted twice

```blade
<form method="POST" action="{{ route('checkout.store') }}">
    @csrf
    @deja
    <button>Place order</button>
</form>
```

```php
Route::post('/checkout', [CheckoutController::class, 'store'])
    ->name('checkout.store')
    ->middleware(Idempotent::using());

public function store(CheckoutRequest $request): RedirectResponse
{
    $order = $this->orders->place($request->user(), $request->validated());

    return to_route('orders.show', $order)->with('status', 'Order placed');
}
```

`@deja` puts a fresh key in a hidden field each time the form is rendered. A double click sends the same key twice, and the order is placed once. A second submission that arrives after the first one finished gets the same redirect, with the "Order placed" message flashed again. One that arrives while the first one still runs gets the `409` error page at once, unless `browser_wait` is set: the browser then waits for the first one and gets the same redirect.

### Webhooks delivered more than once

```php
Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->middleware([VerifyStripeSignature::class, Idempotent::webhook(input: 'id', ttl: 3 * 86400)]);

Route::post('/webhooks/github', GitHubWebhookController::class)
    ->middleware([VerifyGitHubSignature::class, Idempotent::webhook(header: 'X-GitHub-Delivery')]);
```

Providers retry for days when your server is slow. The event id becomes the key, so `charge.succeeded` is handled once even when Stripe sends it three times.

### A queued job that must not run twice

```php
final class SendInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Order $order) {}

    public function middleware(): array
    {
        return [new IdempotentJob("send-invoice:{$this->order->id}")];
    }

    public function handle(Mailer $mailer): void
    {
        $mailer->to($this->order->customer)->send(new InvoiceMail($this->order));
    }
}
```

The worker sent the mail, then was killed before the queue acknowledged the job, so the queue delivers it again. Or an event listener dispatched the job twice. Either way, the second run sees a finished key and is deleted without sending a second mail. If the mail server fails, the job throws, the key is released and the queue retry sends the mail.

### Calling a payment provider with retries

```php
$charge = Http::idempotent()
    ->retry(3, 500)
    ->post('https://psp.example/charges', ['amount' => 5000, 'currency' => 'EUR']);
```

The first try timed out, but the provider had made the charge. The retry carries the same key, so the provider answers with the existing charge instead of charging again.

### A side effect in plain code

```php
public function handle(UserVerified $event): void
{
    $bonusId = Deja::once("welcome-bonus:{$event->user->id}", fn () => $this->wallet->credit($event->user, 10)->id);
}
```

Listeners, observers and commands can run twice. The bonus is credited once, and every later call returns the same id.

### A multi-tenant API

```php
Deja::scope('tenant', fn (Request $request) => $request->route('tenant'));

Route::middleware(Idempotent::using(scope: 'tenant'))->group(function () {
    Route::post('/{tenant}/invoices', StoreInvoiceController::class);
});
```

Two tenants using the same key never see each other's responses.

## How it works

```
                claim()                        complete()
   absent ──────────────────▶ processing ──────────────────▶ completed
     ▲                          │  lease + fingerprint          stored result
     │       release()          │                                    │
     └──────────────────────────┘                                    │
     ▲  exception, unstored status, expired lease                    │
     └───────────────────────────────────────────────────────────────┘
                          ttl elapsed or deja:forget
```

1. The key is computed from the scope, method, host, path and client key, and claimed in one atomic operation that also returns the current state.
2. If the key is free, the request owns it for the lease and runs. The fingerprint is recorded at once, so a different request arriving meanwhile already gets `422`.
3. When the request ends, the response policy decides: store the response (`completed`) or release the key (`absent`).
4. A key in `processing` answers `409`. A key in `completed` replays the stored response, or answers `422` when the fingerprint differs.

## Protecting routes

`Idempotent::using()` returns a middleware string, so its options survive `php artisan route:cache`. Every option is optional and falls back to `config/deja.php`.

```php
use Vherbaut\Deja\Http\Middleware\Idempotent;

Route::post('/payments', StorePaymentController::class)->middleware(Idempotent::using(
    required: true,        // answer 400 when the key is missing
    ttl: 3600,             // seconds a response is replayed
    lease: 30,             // seconds a claim is held while the request runs
    scope: 'token',        // who keys belong to, see Scopes
    format: 'uuid',        // "any" or "uuid"
    store: [409],          // statuses stored on this route on top of the defaults
    dontStore: [404],      // statuses never stored on this route
));
```

The other options are `fingerprint` and `withHeaders` (see [Fingerprints](#fingerprints)), `keyHeader` and `keyInput` (see below), and `keyResolver`, `fingerprinter` and `responsePolicy` (see [Extending](#extending)).

The `deja` alias works too, without options: `->middleware('deja')`. On Laravel 11 and 12, controllers use `HasMiddleware`:

```php
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

final class OrderController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware(Idempotent::using(scope: 'tenant'), only: ['store', 'update'])];
    }
}
```

Only `POST`, `PUT`, `PATCH` and `DELETE` are protected by default (`methods` in the config). Other methods pass through.

### What a client gets back

| Situation | Response |
| --- | --- |
| First request with a key | Runs, the response is stored |
| Same key, same payload, finished | The stored response, with `Idempotency-Replayed: true` |
| Same key, still running | `409` with `Retry-After`, the time left on the lease. With `browser_wait` set, a browser first waits for the first request, then gets its response |
| Same key, another payload | `422` |
| No key on a required route | `400` |
| Key too long, not printable, or not a UUID when required | `400` |

A browser navigation, a request that asks for `text/html` and does not expect JSON such as a form submission, gets the error page of the app, rendered like an `abort(409)`. Laravel ships no page for `400`, `409` and `422`: without your own, a visitor sees a bare "409 Conflict" with no explanation, even when the first submission went through. Add `resources/views/errors/409.blade.php` (and `400`, `422`, or a single `4xx.blade.php`), where `$exception->getMessage()` holds the translated detail, such as "A request with this idempotency key is still being processed." API and JavaScript clients get `application/problem+json` documents ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)):

```json
{
    "type": "https://github.com/vherbaut/laravel-deja#key-in-progress",
    "title": "Request in progress",
    "status": 409,
    "detail": "A request with this idempotency key is still being processed. Retry in 30 seconds."
}
```

### Options are plain values

Route options must survive `route:cache`, so they never hold closures. Custom behaviour is named instead: a scope registered with `Deja::scope()`, or the class name of a `ScopeResolver`, `KeyResolver`, `Fingerprinter` or `ResponsePolicy`.

```php
Idempotent::using(scope: TeamScope::class, responsePolicy: StrictPolicy::class)
```

### Reading the key elsewhere

The key is read from the `Idempotency-Key` header, then from the `_deja_key` input field. A route can name its own header or field; it then reads only those:

```php
Idempotent::using(keyHeader: 'X-Request-Id')
Idempotent::using(keyInput: 'meta.request_id')
```

## The #[Idempotent] attribute

On Laravel 13, protect a controller with the `Vherbaut\Deja\Attributes\Idempotent` attribute instead of a route middleware. It takes the options of `Idempotent::using()`, plus `only` and `except` to pick the actions of a controller.

On one action:

```php
use Vherbaut\Deja\Attributes\Idempotent;
use Vherbaut\Deja\Fingerprinting\Except;

final class PaymentController
{
    #[Idempotent(scope: 'token', ttl: 86400, fingerprint: new Except(['client_timestamp']))]
    public function store(StorePaymentRequest $request): JsonResponse
    {
        // ...
    }

    public function preview(PreviewPaymentRequest $request): JsonResponse
    {
        // not protected
    }
}
```

On the whole controller, every action is protected (reads such as `GET` still pass through):

```php
#[Idempotent(scope: 'tenant', except: ['preview'])]
final class RefundController
{
    public function store(StoreRefundRequest $request): JsonResponse { /* ... */ }

    public function update(UpdateRefundRequest $request, Refund $refund): JsonResponse { /* ... */ }
}
```

The attribute extends Laravel's own `Illuminate\Routing\Attributes\Controllers\Middleware`, so Laravel reads it natively and `route:cache` keeps working. That class only exists since Laravel 13: on Laravel 11 and 12, use `Idempotent::using()` on the route or `HasMiddleware`, as shown above.

## Forms and the @deja directive

`@deja` renders a hidden input holding a fresh UUID:

```blade
<form method="POST" action="/orders">
    @csrf
    @deja
    ...
</form>
```

A double click or a resubmission sends the same key, so the order is created once.

* The CSRF token is left out of the fingerprint, so a refreshed session does not turn a resubmission into a `422`.
* Flashed session data such as `redirect()->with('status', 'Saved')` is stored and flashed again on replay, so the resubmitted form still shows its message (`replay_flash`).
* A failed validation is not stored: Laravel's redirect back to the form releases the key, so the user fixes the form and submits it again with the same key. A redirect with errors you flash yourself, such as `back()->withErrors(...)`, is stored like any other response, because the route may already have charged or saved something; its errors are flashed again on replay. A `ValidationException` always releases the key, even one you throw yourself, so validate before any side effect.
* A second submission that arrives while the first one still runs gets the `409` error page at once, and the browser shows it even though the order went through. Set `browser_wait` (2 seconds is often enough) to make it wait for the first one and get the same redirect instead. Each waiting request holds a PHP worker for up to that long, so keep it short on small worker pools, or disable the submit button once clicked.

## Scopes

A scope separates keys between clients: two users sending the same key never share a response.

| Scope | Keys belong to |
| --- | --- |
| `user` (default) | The authenticated user. Guests fall back to `ip`, `global`, or `401` (`scopes.user.guest_fallback`). |
| `token` | The API token (Sanctum `currentAccessToken()` or Passport `token()`), read through the guard that authenticated the request (`scopes.token.guard`). Keep `auth:sanctum` or `auth:api` on the route: a bearer token reaching a session guard throws `InvalidConfiguration` instead of falling back. Requests without a token fall back to `user`, `ip`, `global`, or `401` (`scopes.token.fallback`). |
| `tenant` | The tenant returned by the `TenantResolver` class configured in `scopes.tenant`, or by `Deja::scope('tenant', ...)`. |
| `ip` | The client IP address. |
| `global` | Everybody. Use it only with keys nobody can guess, see [Security notes](#security-notes). |

Register your own scopes in a service provider:

```php
use Vherbaut\Deja\Facades\Deja;

Deja::scope('team', fn (Request $request) => $request->user()->current_team_id);
Deja::scope('tenant', fn (Request $request) => $request->route('tenant'));
```

The closure returns a string, an int or a `Scope`. Then use the name on a route: `Idempotent::using(scope: 'team')`. A class implementing `Vherbaut\Deja\Contracts\ScopeResolver` works too. An unknown name throws on the first request and lists the registered scopes.

## Fingerprints

The fingerprint covers the method, the host, the path, the query string, the media type, the body and the uploaded files (their field, name, type, size and a hash of their content). JSON keys are sorted, so key order never matters.

Choose the fields per route when a client adds volatile values, like a timestamp or a trace id:

```php
use Vherbaut\Deja\Fingerprinting\Except;
use Vherbaut\Deja\Fingerprinting\Only;

Idempotent::using(fingerprint: new Except(['client_timestamp', 'meta.trace_id']))
Idempotent::using(fingerprint: new Only(['amount', 'currency']))
Idempotent::using(withHeaders: ['X-Account'])
```

Fields use dot notation. `withHeaders` adds request headers to the fingerprint. Top level fields listed in `fingerprint.except` (the CSRF token by default) are left out on every route.

## What gets stored

* `2xx`, `3xx` and `4xx` responses are stored, except `408`, `409`, `422` and `429`. `1xx` and `5xx` are never stored. Change the rules globally in `status`, or per route with `store` and `dontStore` (codes or ranges such as `'5xx'`).
* A response that is not stored releases the key, so the client can retry with it.
* Streamed responses, file downloads and bodies over `max_body_bytes` (1 MiB) cannot be replayed. They release the key and dispatch `NotStorable`; set `unstorable` to `reject` to throw instead during development.
* Bodies over `compress_over_bytes` are stored with gzip when the zlib extension is loaded.
* `Date` and `Set-Cookie` headers are never replayed. Cookies set on the response can be replayed with `replay_cookies`; they are stored unencrypted, so leave it off when they carry secrets.

## Stores

| Driver | Use it when |
| --- | --- |
| `database` (default) | You want keys that survive `cache:clear`, can be listed and pruned. A dedicated `connection` keeps claims out of your transactions: a claim made on it survives a rollback of the app's own transaction. |
| `redis` | You want the fastest claims. Every transition is one atomic Lua script. Needs phpredis or predis. |
| `cache` | You already run a cache store with atomic locks (redis, memcached, dynamodb, database). Name a dedicated store in `cache_store`: the default cache store is wiped by `cache:clear`. It cannot list, filter or prune keys. |

Set the driver with `DEJA_STORE`. All drivers read the application clock, so keep your servers synchronised with NTP.

### Your own driver

```php
Deja::extend('dynamo', fn (Application $app) => new DynamoStore($app->make(DynamoDbClient::class)));
```

Then set `DEJA_STORE=dynamo`. The driver implements `Vherbaut\Deja\Contracts\IdempotencyStore`. Check it against the state machine every driver must follow with the published contract tests:

```php
use Vherbaut\Deja\Testing\IdempotencyStoreContract;

final class DynamoStoreTest extends TestCase
{
    use IdempotencyStoreContract;

    protected function makeStore(): IdempotencyStore
    {
        return new DynamoStore(...);
    }
}
```

## Beyond HTTP

### Run code once: Deja::once()

```php
$invoice = Deja::once("invoice:{$order->id}:send", function () use ($order) {
    $invoice = $this->billing->send($order);

    return ['number' => $invoice->number];
}, ttl: 86400);
```

* The callback runs once per key; later calls return its value without running it.
* Values are stored as JSON, so return `null`, scalars or arrays. A model or another object throws `UnreplayableValue`: return its id instead. The callback has already run when it throws, and the key stays used until its `ttl`: later calls throw it again without running the callback.
* While the key runs elsewhere, `Deja::once()` throws `OnceInProgress`, which carries `retryAfter`.
* An exception releases the key, so the next call runs again.

### Queued jobs: IdempotentJob

```php
use Vherbaut\Deja\Jobs\Middleware\IdempotentJob;

public function middleware(): array
{
    return [new IdempotentJob("sync-order:{$this->order->id}", ttl: 86400)];
}
```

* A key that already ran deletes the job without running it.
* A key running on another worker puts the job back on the queue until its lease ends.
* A job that throws, fails or releases itself releases the key, so its retry runs.
* The lease is the job `timeout` plus 30 seconds, or `lease` from the config. Pass `lease` to override it.
* The job must use the `InteractsWithQueue` trait, as every generated job does.

### Outgoing requests: Http::idempotent()

```php
$response = Http::idempotent()
    ->retry(3, 200)
    ->post('https://psp.example/charges', $payload);
```

Each pending request gets a UUID v7 in the `Idempotency-Key` header (or the header configured in `deja.header`), and keeps it across retries. Pass your own key and header with `Http::idempotent("charge:{$order->id}", 'X-Request-Id')`. Reuse a pending request only for the same operation: it keeps its key.

### Webhooks: Idempotent::webhook()

```php
Idempotent::webhook(header: 'X-GitHub-Delivery')
Idempotent::webhook(input: 'id', ttl: 3 * 86400)
```

The key is the event id of the provider, read from a header or a body field in dot notation. It is required and shared by every sender (`global` scope). A redelivered event is answered with the stored response; the same id with another body answers `422`. Verify the signature before this middleware, and set `ttl` to cover the retry window of the provider. `lease`, `store`, `dontStore` and `fingerprint` are accepted too.

## Testing

```php
use Vherbaut\Deja\Facades\Deja;

it('charges once when the app retries', function () {
    Deja::fake();

    $this->postJson('/api/payments', $payload, ['Idempotency-Key' => 'k1'])->assertCreated();
    $this->postJson('/api/payments', $payload, ['Idempotency-Key' => 'k1'])->assertCreated();

    Deja::assertStored('/api/payments');
    Deja::assertReplayed('/api/payments', times: 1);
});
```

`Deja::fake()` swaps the store for an in-memory one and records what happens; everything else runs for real. The assertions are `assertStored`, `assertReplayed`, `assertNotStored` and `assertConflict` (a `409` or a `422`), each taking the path and, except `assertNotStored`, an optional number of times.

## Commands

```bash
php artisan deja:list --scope=user --id=42 --state=completed --json
php artisan deja:forget --key=7c1d3f5e-4b0a-4e8b-9a8e-3f0f2c7d9b11
php artisan deja:forget --scope=user --id=42
php artisan deja:prune
```

* `deja:list` shows the live keys, filtered by `--scope`, `--id`, `--key` and `--state`, as a table or `--json`.
* `deja:forget` frees keys so they can be used again, for example after fixing a bug that stored a wrong response. It takes `--key`, `--scope` and `--id`, or `--all`, asks for confirmation unless `--force`, and dispatches `KeysForgotten` for your audit log.
* `deja:prune` deletes expired keys. Schedule it on the database and redis drivers:

```php
Schedule::command('deja:prune')->hourly();
```

The cache driver lets keys expire on their own and cannot list or forget them by filter.

## Events

| Event | Dispatched when |
| --- | --- |
| `KeyClaimed` | A key is claimed and the work starts |
| `ResponseStored` | A result is stored |
| `ResponseReplayed` | A stored result is replayed |
| `KeyInProgress` | A key is still running (409) |
| `FingerprintMismatch` | A key comes back with another payload (422) |
| `KeyReleased` | A key is released after an error, a validation failure or an unstored status, with the reason |
| `NotStorable` | A response cannot be stored, with the reason |
| `OwnershipLost` | A lease expired and another request took the key over |
| `KeysForgotten` | `deja:forget` removed keys |

All live in `Vherbaut\Deja\Events`. Listen to `ResponseReplayed` and `FingerprintMismatch` to measure how often clients retry, and to `OwnershipLost` to find requests slower than their lease.

## Errors

Render errors your own way:

```php
Deja::renderErrorsUsing(fn (Problem $problem, Request $request) => response()->json([
    'error' => $problem->type->value,
], $problem->status, $problem->headers));
```

Or bind your own `ProblemRenderer` in `problem_renderer`. The default renderer sends browser navigations to the exception handler of the app, so `resources/views/errors/{status}.blade.php` styles them. Messages come from the `deja::errors` translations; publish them with `--tag=deja-translations` to change the wording or add a language.

## Error types

The `type` of every error document links to one of these sections.

### missing-key

`400`. The route requires a key and the request carries none, neither in the header nor in the input field (or in the header or field the route names). Send a new key, such as a UUID, with every new operation.

### invalid-key

`400`. The key is empty, longer than `max_length`, holds characters other than printable ASCII, or is not a UUID on a route that requires one.

### fingerprint-mismatch

`422`. The key was already used with a different request: another payload, path or method. A key belongs to one operation; send a new key for a new operation. Volatile fields can be left out of the fingerprint, see [Fingerprints](#fingerprints).

### key-in-progress

`409`. A request with this key is still running. Wait for the number of seconds given in `Retry-After`, then retry with the same key to get its result.

## Extending

Every building block is a contract from `Vherbaut\Deja\Contracts`, swapped globally in the config or per route by class name.

| Contract | Decides | Config key | Route option |
| --- | --- | --- | --- |
| `KeyResolver` | Where the key is read | `key_resolver` | `keyResolver` |
| `ScopeResolver` | Who the key belongs to | `scope` | `scope` |
| `Fingerprinter` | What makes two requests equal | `fingerprinter` | `fingerprinter` |
| `ResponsePolicy` | Which responses are stored | `response_policy` | `responsePolicy` |
| `ProblemRenderer` | How errors look | `problem_renderer` | |
| `IdempotencyStore` | Where keys live | `store` with `Deja::extend()` | |
| `TenantResolver` | The tenant of the `tenant` scope | `scopes.tenant` | |

For example, a policy that also stores `409` answers from your own conflicts:

```php
final class StoreConflicts implements ResponsePolicy
{
    public function __construct(private DefaultResponsePolicy $default) {}

    public function shouldStore(Response $response, RouteOptions $options): bool
    {
        return $response->getStatusCode() === 409 || $this->default->shouldStore($response, $options);
    }
}

Route::post('/bookings', StoreBookingController::class)
    ->middleware(Idempotent::using(responsePolicy: StoreConflicts::class));
```

## Configuration reference

| Key | Default | Meaning |
| --- | --- | --- |
| `store` | `database` (`DEJA_STORE`) | `database`, `redis`, `cache` or a driver added with `Deja::extend()` |
| `connection` | `null` (`DEJA_DB_CONNECTION`) | Database connection of the database driver |
| `table` | `deja_keys` | Table of the database driver |
| `redis_connection` | `default` (`DEJA_REDIS_CONNECTION`) | Redis connection of the redis driver |
| `cache_store` | `null` (`DEJA_CACHE_STORE`) | Cache store of the cache driver; null uses the default store, which `cache:clear` wipes |
| `ttl` | `86400` | Seconds a completed response is replayed |
| `lease` | `60` | Seconds a claim is held while the work runs |
| `header` | `Idempotency-Key` | Header carrying the key |
| `input` | `_deja_key` | Input field carrying the key, filled by `@deja` |
| `required` | `true` | Answer `400` when the key is missing |
| `max_length` | `255` | Longest accepted key |
| `format` | `any` | `any` or `uuid` |
| `methods` | `POST`, `PUT`, `PATCH`, `DELETE` | Protected methods |
| `scope` | `user` | Default scope |
| `scopes.user.guard` | `null` | Guard of the `user` scope |
| `scopes.user.guest_fallback` | `ip` | `ip`, `global` or `null` (401) for guests |
| `scopes.token.guard` | `null` | Guard of the `token` scope |
| `scopes.token.fallback` | `user` | `user`, `ip`, `global` or `null` (401) without a token |
| `scopes.tenant` | `null` | `TenantResolver` class of the `tenant` scope |
| `fingerprint.except` | `['_token']` | Fields left out of every fingerprint |
| `status.store` | `[]` | Statuses stored on top of the defaults |
| `status.dont_store` | `[408, 409, 422, 429]` | Statuses never stored |
| `unstorable` | `release` | `release` or `reject` for responses that cannot be stored |
| `max_body_bytes` | `1048576` | Largest stored body, `null` for no limit |
| `compress_over_bytes` | `1024` | Gzip bodies above this size, `null` never |
| `replay_cookies` | `false` | Replay cookies set on the response |
| `replay_flash` | `true` | Replay flashed session data |
| `strip_headers` | `[]` | Headers never replayed, on top of `Date` and `Set-Cookie` |
| `replay_header` | `Idempotency-Replayed` | Header marking replayed responses |
| `browser_wait` | `null` | Seconds a browser waits for a key in progress before getting `409`; each waiting request holds a PHP worker. `null` never waits |
| `key_resolver`, `fingerprinter`, `response_policy`, `problem_renderer` | Built in classes | See [Extending](#extending) |

## Security notes

* **Keys in the `global` scope are shared by everyone.** Anybody who knows a key can read its stored response. Use `global` only with keys nobody can guess: random UUIDs, or the event ids of a webhook whose signature you verify first.
* **Stored responses are stored as they are.** They live in your database or Redis, unencrypted. Avoid idempotency on routes returning secrets, or keep a short `ttl`.
* **Keys are hashed.** The table holds a SHA256 of the key, plus the client key for listing and support.
* **Clocks matter.** Leases and expiry use the application clock. Keep servers synchronised.

Report vulnerabilities as described in [SECURITY.md](SECURITY.md).

## Upgrading

See [CHANGELOG.md](CHANGELOG.md) for the changes of each release and the steps to upgrade from 0.1, 1.0 and 1.1.

## Licence

Released under the [MIT licence](LICENSE).
