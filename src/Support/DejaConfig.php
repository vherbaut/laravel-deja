<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Support;

use Illuminate\Contracts\Config\Repository;
use Vherbaut\Deja\Enums\KeyFormat;
use Vherbaut\Deja\Enums\UnstorableStrategy;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;

/** Typed, validated access to the deja configuration file. */
final readonly class DejaConfig
{
    /**
     * Create the accessor.
     *
     * @param Repository $config The application configuration.
     */
    public function __construct(
        private Repository $config,
    ) {}

    /**
     * Return the store driver name.
     *
     * @return string The driver, such as "database" or "cache".
     */
    public function store(): string
    {
        return $this->string('store');
    }

    /**
     * Return the database connection of the database driver.
     *
     * @return string|null The connection name, or null for the default connection.
     */
    public function connection(): ?string
    {
        return $this->nullableString('connection');
    }

    /**
     * Return the table of the database driver.
     *
     * @return string The table name.
     */
    public function table(): string
    {
        return $this->string('table');
    }

    /**
     * Return the Redis connection of the redis driver.
     *
     * @return string The connection name.
     */
    public function redisConnection(): string
    {
        return $this->string('redis_connection');
    }

    /**
     * Return the cache store of the cache driver.
     *
     * @return string|null The cache store name, or null for the default store.
     */
    public function cacheStore(): ?string
    {
        return $this->nullableString('cache_store');
    }

    /**
     * Return how long completed results are kept.
     *
     * @return int The ttl in seconds.
     */
    public function ttl(): int
    {
        return $this->positiveInt('ttl');
    }

    /**
     * Return how long a claim is held.
     *
     * @return int The lease in seconds.
     */
    public function lease(): int
    {
        return $this->positiveInt('lease');
    }

    /**
     * Return the request header that carries the key.
     *
     * @return string The header name.
     */
    public function header(): string
    {
        return $this->string('header');
    }

    /**
     * Return the input field that carries the key.
     *
     * @return string The field name.
     */
    public function input(): string
    {
        return $this->string('input');
    }

    /**
     * Tell whether a missing key is rejected.
     *
     * @return bool True when a key is required.
     */
    public function required(): bool
    {
        return $this->bool('required');
    }

    /**
     * Return the maximum key length.
     *
     * @return int The length, at most 255 to fit the database column.
     */
    public function maxLength(): int
    {
        $length = $this->positiveInt('max_length');

        if ($length > 255) {
            throw InvalidConfiguration::forKey('max_length', 'an integer between 1 and 255');
        }

        return $length;
    }

    /**
     * Return the default key format.
     *
     * @return KeyFormat The format.
     */
    public function format(): KeyFormat
    {
        return KeyFormat::tryFrom($this->string('format'))
            ?? throw InvalidConfiguration::forKey('format', 'one of "any" or "uuid"');
    }

    /**
     * Return the protected HTTP methods.
     *
     * @return list<string> The upper-cased methods.
     */
    public function methods(): array
    {
        return array_map(strtoupper(...), $this->strings('methods'));
    }

    /**
     * Return the default scope name.
     *
     * @return string The scope name.
     */
    public function scope(): string
    {
        return $this->string('scope');
    }

    /**
     * Return the guard used by the user scope.
     *
     * @return string|null The guard, or null for the default guard.
     */
    public function userGuard(): ?string
    {
        return $this->nullableString('scopes.user.guard');
    }

    /**
     * Return the guard used by the token scope.
     *
     * @return string|null The guard, or null for the default guard.
     */
    public function tokenGuard(): ?string
    {
        return $this->nullableString('scopes.token.guard');
    }

    /**
     * Return the scope used by the token scope for requests without an identifiable token.
     *
     * @return string|null "user", "ip", "global", or null to reject them.
     */
    public function tokenFallback(): ?string
    {
        $fallback = $this->nullableString('scopes.token.fallback');

        if (! in_array($fallback, [null, 'user', 'ip', 'global'], true)) {
            throw InvalidConfiguration::forKey('scopes.token.fallback', 'one of "user", "ip", "global" or null');
        }

        return $fallback;
    }

    /**
     * Return the TenantResolver class of the tenant scope.
     *
     * @return string The class name.
     *
     * @throws InvalidConfiguration When no tenant resolver is configured.
     */
    public function tenantResolver(): string
    {
        return $this->nullableString('scopes.tenant')
            ?? throw InvalidConfiguration::forKey('scopes.tenant', "the class name of a TenantResolver, or register the scope with Deja::scope('tenant', fn (Request \$request) => ...)");
    }

    /**
     * Return the largest body stored for replay, before compression.
     *
     * @return int|null The limit in bytes, or null for no limit.
     */
    public function maxBodyBytes(): ?int
    {
        return $this->nullablePositiveInt('max_body_bytes');
    }

    /**
     * Return the body size from which stored bodies are compressed with gzip.
     *
     * @return int|null The threshold in bytes, or null to never compress.
     */
    public function compressOverBytes(): ?int
    {
        return $this->nullablePositiveInt('compress_over_bytes');
    }

    /**
     * Tell whether cookies set on the response are replayed.
     *
     * @return bool True to replay them.
     */
    public function replayCookies(): bool
    {
        return $this->bool('replay_cookies');
    }

    /**
     * Tell whether session flash data is flashed again on replay.
     *
     * @return bool True to flash it again.
     */
    public function replayFlash(): bool
    {
        return $this->bool('replay_flash');
    }

    /**
     * Return the scope used for guests by the user scope.
     *
     * @return string|null "ip", "global", or null to reject guests.
     */
    public function guestFallback(): ?string
    {
        $fallback = $this->nullableString('scopes.user.guest_fallback');

        if (! in_array($fallback, [null, 'ip', 'global'], true)) {
            throw InvalidConfiguration::forKey('scopes.user.guest_fallback', 'one of "ip", "global" or null');
        }

        return $fallback;
    }

    /**
     * Return the input fields left out of the fingerprint.
     *
     * @return list<string> The field names.
     */
    public function fingerprintExcept(): array
    {
        return $this->strings('fingerprint.except');
    }

    /**
     * Return the statuses stored by the global configuration.
     *
     * @return list<int|string> Codes or ranges such as "5xx".
     */
    public function statusStore(): array
    {
        return $this->rules('status.store');
    }

    /**
     * Return the statuses never stored by the global configuration.
     *
     * @return list<int|string> Codes or ranges such as "5xx".
     */
    public function statusDontStore(): array
    {
        return $this->rules('status.dont_store');
    }

    /**
     * Return what to do with responses that cannot be stored.
     *
     * @return UnstorableStrategy The strategy.
     */
    public function unstorable(): UnstorableStrategy
    {
        return UnstorableStrategy::tryFrom($this->string('unstorable'))
            ?? throw InvalidConfiguration::forKey('unstorable', 'one of "release" or "reject"');
    }

    /**
     * Return the extra headers never replayed.
     *
     * @return list<string> The header names.
     */
    public function stripHeaders(): array
    {
        return $this->strings('strip_headers');
    }

    /**
     * Return how long a browser request waits for the same key to finish before answering 409.
     *
     * @return int|null The wait in seconds, or null to answer 409 at once.
     */
    public function browserWait(): ?int
    {
        return $this->nullablePositiveInt('browser_wait');
    }

    /**
     * Return the header that marks replayed responses.
     *
     * @return string The header name.
     */
    public function replayHeader(): string
    {
        return $this->string('replay_header');
    }

    /**
     * Return the class bound to a contract.
     *
     * @param string $key The configuration key, such as "fingerprinter".
     * @return class-string The class name.
     */
    public function implementation(string $key): string
    {
        $class = $this->string($key);

        if (! class_exists($class)) {
            throw InvalidConfiguration::forKey($key, 'an existing class name');
        }

        return $class;
    }

    /**
     * Read a required string.
     *
     * @param string $key The key under "deja".
     * @return string The value.
     */
    private function string(string $key): string
    {
        $value = $this->config->get("deja.{$key}");

        if (! is_string($value) || $value === '') {
            throw InvalidConfiguration::forKey($key, 'a non empty string');
        }

        return $value;
    }

    /**
     * Read an optional string.
     *
     * @param string $key The key under "deja".
     * @return string|null The value, or null when empty.
     */
    private function nullableString(string $key): ?string
    {
        $value = $this->config->get("deja.{$key}");

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw InvalidConfiguration::forKey($key, 'a string or null');
        }

        return $value;
    }

    /**
     * Read a positive integer.
     *
     * @param string $key The key under "deja".
     * @return int The value.
     */
    private function positiveInt(string $key): int
    {
        $value = $this->config->get("deja.{$key}");

        if (! is_int($value) || $value < 1) {
            throw InvalidConfiguration::forKey($key, 'a positive integer');
        }

        return $value;
    }

    /**
     * Read an optional positive integer.
     *
     * @param string $key The key under "deja".
     * @return int|null The value, or null when disabled.
     */
    private function nullablePositiveInt(string $key): ?int
    {
        $value = $this->config->get("deja.{$key}");

        if ($value !== null && (! is_int($value) || $value < 1)) {
            throw InvalidConfiguration::forKey($key, 'a positive integer or null');
        }

        return $value;
    }

    /**
     * Read a boolean.
     *
     * @param string $key The key under "deja".
     * @return bool The value.
     */
    private function bool(string $key): bool
    {
        $value = $this->config->get("deja.{$key}");

        if (! is_bool($value)) {
            throw InvalidConfiguration::forKey($key, 'a boolean');
        }

        return $value;
    }

    /**
     * Read a list of strings.
     *
     * @param string $key The key under "deja".
     * @return list<string> The values.
     */
    private function strings(string $key): array
    {
        $values = $this->config->get("deja.{$key}", []);

        if (! is_array($values)) {
            throw InvalidConfiguration::forKey($key, 'a list of strings');
        }

        $strings = [];

        foreach ($values as $value) {
            if (! is_string($value)) {
                throw InvalidConfiguration::forKey($key, 'a list of strings');
            }

            $strings[] = $value;
        }

        return $strings;
    }

    /**
     * Read a list of status rules.
     *
     * @param string $key The key under "deja".
     * @return list<int|string> The rules.
     */
    private function rules(string $key): array
    {
        $values = $this->config->get("deja.{$key}", []);

        if (! is_array($values)) {
            throw InvalidConfiguration::forKey($key, 'a list of status codes or ranges');
        }

        $rules = [];

        foreach ($values as $value) {
            if (! is_int($value) && ! is_string($value)) {
                throw InvalidConfiguration::forKey($key, 'a list of status codes or ranges');
            }

            $rules[] = $value;
        }

        return $rules;
    }
}
