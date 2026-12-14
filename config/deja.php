<?php

declare(strict_types=1);
use Vherbaut\Deja\Fingerprinting\RequestFingerprinter;
use Vherbaut\Deja\Http\ProblemJsonRenderer;
use Vherbaut\Deja\Keys\HeaderOrInputKeyResolver;
use Vherbaut\Deja\Policies\DefaultResponsePolicy;

return [

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    |
    | Where keys, their state and their stored responses live. "database" is
    | the recommended default: it survives cache:clear and can be listed and
    | pruned. "cache" is a fallback driver that needs a cache store with
    | atomic locks (redis, memcached, dynamodb or database).
    |
    | Supported: "database", "redis", "cache", or the name of a driver added
    | with Deja::extend('name', fn ($app) => new YourStore(...)).
    |
    */

    'store' => env('DEJA_STORE', 'database'),

    // Database driver: a dedicated connection keeps claims out of your
    // application transactions. Null uses the default connection.
    'connection' => env('DEJA_DB_CONNECTION'),

    'table' => 'deja_keys',

    // Redis driver: the connection from config/database.php. Keys are named
    // deja:<sha256>, plus a deja:index sorted set used to list and prune them.
    'redis_connection' => env('DEJA_REDIS_CONNECTION', 'default'),

    // Cache driver: name a dedicated cache store, separate from the application
    // cache so that cache:clear does not wipe idempotency guarantees. Null
    // uses the default cache store, which cache:clear wipes.
    'cache_store' => env('DEJA_CACHE_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Durations
    |--------------------------------------------------------------------------
    |
    | "ttl" is how long a completed response is replayed, in seconds.
    | "lease" is how long a claim is held while the request runs; once it
    | expires, another request may take the key over. Keep it above the
    | duration of your slowest idempotent request.
    |
    */

    'ttl' => 86400,

    'lease' => 60,

    /*
    |--------------------------------------------------------------------------
    | Keys
    |--------------------------------------------------------------------------
    |
    | The key is read from the header first, then from the input field that
    | the @deja Blade directive fills. A route without a key answers 400
    | when "required" is true, and runs without protection otherwise. A
    | route can read its key elsewhere with Idempotent::using(keyHeader: ...)
    | or keyInput, as Idempotent::webhook() does.
    |
    | "format" accepts "any" or "uuid". Keys longer than "max_length" (at
    | most 255) or holding non printable characters answer 400.
    |
    */

    'header' => 'Idempotency-Key',

    'input' => '_deja_key',

    'required' => true,

    'max_length' => 255,

    'format' => 'any',

    /*
    |--------------------------------------------------------------------------
    | Methods
    |--------------------------------------------------------------------------
    |
    | Only these methods are protected; any other method passes through.
    |
    */

    'methods' => ['POST', 'PUT', 'PATCH', 'DELETE'],

    /*
    |--------------------------------------------------------------------------
    | Scopes
    |--------------------------------------------------------------------------
    |
    | The scope separates keys between clients. "user" uses the
    | authenticated user of the given guard (null for the default guard).
    | Guests fall back to "guest_fallback": "ip", "global", or null to
    | answer 401. The fallback is recorded as the scope type, so it is
    | always visible in stored keys.
    |
    | "token" uses the API token of the request (Sanctum currentAccessToken()
    | or Passport token()), so two tokens of one user never share keys.
    | Requests without an identifiable token, like Sanctum SPA requests, use
    | "fallback": "user", "ip", "global", or null to answer 401.
    |
    | "tenant" asks the TenantResolver class named by "tenant" for the tenant
    | identifier. Deja::scope('tenant', fn (Request $request) => ...) takes
    | precedence over it.
    |
    | Built in: "user", "token", "tenant", "ip", "global". Register your own
    | scopes with Deja::scope('team', fn (Request $request) => ...) or use
    | the class name of a ScopeResolver.
    |
    */

    'scope' => 'user',

    'scopes' => [
        'user' => [
            'guard' => null,
            'guest_fallback' => 'ip',
        ],
        'token' => [
            // The guard that reads API tokens, such as "sanctum". Null uses the
            // guard of the request: keep auth:sanctum or auth:api on the route.
            'guard' => null,
            'fallback' => 'user',
        ],
        'tenant' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Fingerprint
    |--------------------------------------------------------------------------
    |
    | Top level input fields left out of the request fingerprint. The CSRF
    | token is excluded so that a session refresh does not turn a legitimate
    | form resubmission into a 422.
    |
    */

    'fingerprint' => [
        'except' => ['_token'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stored statuses
    |--------------------------------------------------------------------------
    |
    | 2xx, 3xx and 4xx responses are stored and replayed, except the codes
    | in "dont_store". 1xx and 5xx are never stored unless listed in
    | "store". A response that is not stored releases the key, so the client
    | can retry with the same key. Rules accept codes or ranges like "5xx".
    |
    */

    'status' => [
        'store' => [],
        'dont_store' => [408, 409, 422, 429],
    ],

    /*
    |--------------------------------------------------------------------------
    | Responses
    |--------------------------------------------------------------------------
    |
    | Streamed and file responses, and bodies larger than "max_body_bytes"
    | (counted before compression, null for no limit), cannot be replayed.
    | "unstorable" decides what happens to them: "release" frees the key and
    | dispatches a NotStorable event, "reject" also throws so you notice
    | during development.
    |
    | Bodies larger than "compress_over_bytes" are stored with gzip when the
    | zlib extension is loaded (null never compresses).
    |
    | Date and Set-Cookie headers are never replayed as headers; add more
    | headers to "strip_headers". "replay_header" marks replayed responses.
    |
    | "replay_cookies" replays the cookies set on the response itself, such
    | as withCookie(); they are stored unencrypted, so leave it off when they
    | carry secrets. Cookies queued with Cookie::queue() and the session
    | cookie are added outside this middleware and are never stored.
    |
    | "replay_flash" stores the session data flashed during the request, such
    | as redirect()->with('status', ...), and flashes it again on replay, so
    | a resubmitted form still shows its message. Only JSON values are kept.
    |
    */

    'unstorable' => 'release',

    'max_body_bytes' => 1048576,

    'compress_over_bytes' => 1024,

    'replay_cookies' => false,

    'replay_flash' => true,

    'strip_headers' => [],

    'replay_header' => 'Idempotency-Replayed',

    /*
    |--------------------------------------------------------------------------
    | Browser wait
    |--------------------------------------------------------------------------
    |
    | A double click sends the second submission while the first one still
    | runs, and gets 409 at once by default: browsers see an error page. Set
    | "browser_wait" to a few seconds to make such a request wait for the
    | first one, then get its response replayed, such as the redirect of a
    | form. Each waiting request holds a PHP worker for up to that long, so
    | keep it short on small worker pools. API clients never wait.
    |
    */

    'browser_wait' => null,

    /*
    |--------------------------------------------------------------------------
    | Implementations
    |--------------------------------------------------------------------------
    |
    | Swap any building block for your own class implementing the matching
    | contract from Vherbaut\Deja\Contracts. A route can also override the
    | key resolver, the fingerprinter and the response policy with
    | Idempotent::using(keyResolver: ..., fingerprinter: ..., responsePolicy: ...).
    |
    */

    'key_resolver' => HeaderOrInputKeyResolver::class,

    'fingerprinter' => RequestFingerprinter::class,

    'response_policy' => DefaultResponsePolicy::class,

    'problem_renderer' => ProblemJsonRenderer::class,

];
