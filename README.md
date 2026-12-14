# laravel-deja

Idempotency for Laravel. A request, a queued job or a block of code carrying the same key runs once, and every repeat gets the first result back.

[Lire en français](README.fr.md)

```php
Route::post('/orders', StoreOrderController::class)
    ->middleware(Idempotent::using());
```

```http
POST /orders
Idempotency-Key: 7c1d3f5e-4b0a-4e8b-9a8e-3f0f2c7d9b11
```

The first request runs and its response is stored. A retry with the same key and the same payload gets the stored response, marked with `Idempotency-Replayed: true`, and the controller does not run again.

## Contents

* [Guarantees](#guarantees)
* [Installation](#installation)
* [Protecting routes](#protecting-routes)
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
* [Security notes](#security-notes)
* [Upgrading](#upgrading)
* [Credits](#credits)

## Guarantees

* **One execution per key.** A key is claimed atomically before the controller runs: a unique insert on the database, a Lua script on Redis, an atomic `add` on the cache. Two concurrent requests with the same key never both run. The test suite checks this with real processes racing on MySQL, PostgreSQL, SQLite, Redis and cache stores.
* **Keys never leak across routes or clients.** The stored key is a SHA256 of the scope, the HTTP method, the host, the path and the client key. `PATCH /orders/1` and `PATCH /orders/2` with the same client key are two different keys.
* **A changed payload is refused.** Every claim records a fingerprint of the request. The same key with another payload answers `422`, never a replay of an unrelated response.
* **A request still running answers `409`** with a `Retry-After` header, instead of running twice.
* **Failures can be retried.** Server errors, exceptions and responses that cannot be stored release the key, so the client retries with the same key.
* **A crashed request does not lock its key forever.** A claim is a lease. Once it expires, another request takes the key over, and the first owner can no longer write its result.

Requires PHP 8.2 or later and Laravel 11, 12 or 13.

## Installation

```bash
composer require vherbaut/laravel-deja
php artisan vendor:publish --tag=deja-config
php artisan vendor:publish --tag=deja-migrations
php artisan migrate
```

The database driver is the default. The migrations create the `deja_keys` table. Translations can be published with `--tag=deja-translations` (English and French are included).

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
    dontStore: [404],      // statuses never stored on this route
));
```

The `deja` alias works too, without options: `->middleware('deja')`.

In a controller, use `HasMiddleware`:

```php
public static function middleware(): array
{
    return [new Middleware(Idempotent::using(scope: 'tenant'), only: ['store'])];
}
```

On Laravel 13, the `Idempotent` attribute takes the same options:

```php
use Vherbaut\Deja\Attributes\Idempotent;

#[Idempotent(ttl: 60, dontStore: [409])]
public function store(StoreOrderRequest $request): JsonResponse
```

Only `POST`, `PUT`, `PATCH` and `DELETE` are protected by default (`methods` in the config).

### What a client gets back

| Situation | Response |
| --- | --- |
| First request with a key | Runs, the response is stored |
| Same key, same payload, finished | The stored response, with `Idempotency-Replayed: true` |
| Same key, still running | `409` with `Retry-After` |
| Same key, another payload | `422` |
| No key on a required route | `400` |
| Key too long, not printable, or not a UUID when required | `400` |

Errors are `application/problem+json` documents ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)), translated in English and French.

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

## Forms and the @deja directive

Classic forms get a fresh key per rendered form:

```blade
<form method="POST" action="/orders">
    @csrf
    @deja
    ...
</form>
```

A double click or a resubmission sends the same key, so the order is created once. The CSRF token is left out of the fingerprint, so a refreshed session does not turn a resubmission into a `422`. Flashed session data such as `redirect()->with('status', 'Saved')` is stored and flashed again on replay, so the resubmitted form still shows its message (`replay_flash`).

## Scopes

A scope separates keys between clients: two users sending the same key never share a response.

| Scope | Keys belong to |
| --- | --- |
| `user` (default) | The authenticated user. Guests fall back to `ip`, `global`, or `401`. |
| `token` | The API token (Sanctum `currentAccessToken()` or Passport `token()`). Requests without one fall back to `user`, `ip`, `global`, or `401`. |
| `tenant` | The tenant returned by the `TenantResolver` class configured in `deja.scopes.tenant`. |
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

The fingerprint covers the method, the host, the path, the query string, the media type, the body and the uploaded files (hashed by content). JSON keys are sorted, so key order never matters.

Choose the fields per route when a client adds volatile values:

```php
use Vherbaut\Deja\Fingerprinting\Except;
use Vherbaut\Deja\Fingerprinting\Only;

Idempotent::using(fingerprint: new Except(['client_timestamp', 'meta.trace_id']))
Idempotent::using(fingerprint: new Only(['amount', 'currency']))
Idempotent::using(withHeaders: ['X-Account'])
```

Fields use dot notation. `withHeaders` adds request headers to the fingerprint.

## What gets stored

* `2xx`, `3xx` and `4xx` responses are stored, except `408`, `409`, `422` and `429`. `1xx` and `5xx` are never stored. Change the rules globally in `status`, or per route with `store` and `dontStore` (codes or ranges such as `'5xx'`).
* A response that is not stored releases the key, so the client can retry with it.
* Streamed responses, file downloads and bodies over `max_body_bytes` (1 MiB) cannot be replayed. They release the key and dispatch `NotStorable`; set `unstorable` to `reject` to throw instead during development.
* Bodies over `compress_over_bytes` are stored with gzip when the zlib extension is loaded.
* `Date` and `Set-Cookie` headers are never replayed. Cookies set on the response can be replayed with `replay_cookies`; they are stored unencrypted, so leave it off when they carry secrets.

## Stores

| Driver | Use it when |
| --- | --- |
| `database` (default) | You want keys that survive `cache:clear`, can be listed and pruned. A dedicated `connection` keeps claims out of your transactions. |
| `redis` | You want the fastest claims. Every transition is one atomic Lua script. Needs phpredis or predis. |
| `cache` | You already run a cache store with atomic locks (redis, memcached, dynamodb, database). It cannot list, filter or prune keys. |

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
});
```

The callback runs once per key; later calls return its value without running it. Values are stored as JSON, so return `null`, scalars or arrays. A model or another object throws `UnreplayableValue`: return its id instead. While the key runs elsewhere, `Deja::once()` throws `OnceInProgress`, which carries `retryAfter`. An exception releases the key. `ttl` and `lease` are optional named arguments.

### Queued jobs: IdempotentJob

```php
use Vherbaut\Deja\Jobs\Middleware\IdempotentJob;

public function middleware(): array
{
    return [new IdempotentJob("sync-order:{$this->order->id}")];
}
```

* A key that already ran deletes the job without running it.
* A key running on another worker puts the job back on the queue until its lease ends.
* A job that throws, fails or releases itself releases the key, so its retry runs.
* The lease is the job `timeout` plus 30 seconds, or `lease` from the config. Pass `ttl` and `lease` to override.

### Outgoing requests: Http::idempotent()

```php
$response = Http::idempotent()
    ->retry(3, 200)
    ->post('https://psp.example/charges', $payload);
```

Each pending request gets a UUID v7 in the `Idempotency-Key` header (or the header configured in `deja.header`), and keeps it across retries. Pass your own key and header with `Http::idempotent($key, 'X-Request-Id')`. Reuse a pending request only for the same operation: it keeps its key.

### Webhooks

```php
Route::post('/webhooks/github', GitHubWebhookController::class)
    ->middleware([VerifyGitHubSignature::class, Idempotent::webhook(header: 'X-GitHub-Delivery')]);

Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->middleware([VerifyStripeSignature::class, Idempotent::webhook(input: 'id', ttl: 3 * 86400)]);
```

The key is the event id of the provider, read from a header or a body field. It is required and shared by every sender (`global` scope). A redelivered event is answered with the stored response; the same id with another body answers `422`. Verify the signature before this middleware, and set `ttl` to cover the retry window of the provider.

## Testing

```php
use Vherbaut\Deja\Facades\Deja;

Deja::fake();

$this->postJson('/orders', $payload, ['Idempotency-Key' => 'k1']);
$this->postJson('/orders', $payload, ['Idempotency-Key' => 'k1']);

Deja::assertStored('/orders');
Deja::assertReplayed('/orders', times: 1);
Deja::assertNotStored('/refunds');
Deja::assertConflict('/orders');   // a 409 or a 422
```

`Deja::fake()` swaps the store for an in-memory one and records what happens; everything else runs for real.

## Commands

```bash
php artisan deja:list --scope=user --id=42 --state=completed --json
php artisan deja:forget --key=7c1d3f5e-4b0a-4e8b-9a8e-3f0f2c7d9b11
php artisan deja:forget --scope=user --id=42
php artisan deja:prune
```

`deja:list` shows the live keys. `deja:forget` frees keys so they can be used again; it asks for confirmation unless `--force`, and dispatches `KeysForgotten` for your audit log. `deja:prune` deletes expired keys; schedule it on the database and redis drivers:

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
| `KeyReleased` | A key is released after an error or an unstored status |
| `NotStorable` | A response cannot be stored, with the reason |
| `OwnershipLost` | A lease expired and another request took the key over |
| `KeysForgotten` | `deja:forget` removed keys |

All live in `Vherbaut\Deja\Events`.

## Errors

Render errors your own way:

```php
Deja::renderErrorsUsing(fn (Problem $problem, Request $request) => response()->json([
    'error' => $problem->type->value,
], $problem->status, $problem->headers));
```

Or bind your own `ProblemRenderer` in `problem_renderer`. The key resolver, the fingerprinter and the response policy can be swapped the same way in the config.

## Security notes

* **Keys in the `global` scope are shared by everyone.** Anybody who knows a key can read its stored response. Use `global` only with keys nobody can guess: random UUIDs, or the event ids of a webhook whose signature you verify first.
* **Stored responses are stored as they are.** They live in your database or Redis, unencrypted. Avoid idempotency on routes returning secrets, or keep a short `ttl`.
* **Keys are hashed.** The table holds a SHA256 of the key, plus the client key for listing and support.
* **Clocks matter.** Leases and expiry use the application clock. Keep servers synchronised.

Report vulnerabilities as described in [SECURITY.md](SECURITY.md).

## Upgrading

See [CHANGELOG.md](CHANGELOG.md) for the changes of each release and the steps to upgrade from 0.1.

## Credits

laravel-deja was written from scratch. Thanks to [Wendell Adriel](https://github.com/WendellAdriel) for [laravel-idempotency](https://github.com/WendellAdriel/laravel-idempotency), which showed how much Laravel needed a package for this.

Released under the [MIT licence](LICENSE).
