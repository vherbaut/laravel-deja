<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\ClaimResult;
use Vherbaut\Deja\Claims\Completed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\KeyState;
use Vherbaut\Deja\Exceptions\ClaimFailed;
use Vherbaut\Deja\Exceptions\UnsafeStore;
use Vherbaut\Deja\Exceptions\UnsupportedOperation;

/** Stores keys in a Laravel cache store; add() makes the claim atomic and a lock guards every transition. */
final readonly class CacheStore implements IdempotencyStore
{
    private const PREFIX = 'deja:';

    private const LOCK_SECONDS = 10;

    private LockProvider $locks;

    /**
     * Create the store on a cache repository whose store provides atomic locks.
     *
     * @param Repository $cache The cache repository.
     * @param int $lockWait Seconds to wait for a transition lock.
     *
     * @throws UnsafeStore When the cache store cannot provide locks.
     */
    public function __construct(
        private Repository $cache,
        private int $lockWait = 5,
    ) {
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            throw UnsafeStore::withoutLocks($store::class);
        }

        $this->locks = $store;
    }

    /**
     * Claim the key with add(), falling back to a locked read when the key already exists.
     *
     * @param IdempotencyKey $key The key to claim.
     * @param string $fingerprint The request fingerprint.
     * @param int $leaseSeconds The lease duration.
     * @return ClaimResult Claimed, InProgress or Completed.
     *
     * @throws ClaimFailed When the key keeps vanishing between add() and get().
     * @throws LockTimeoutException When the transition lock cannot be acquired.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult
    {
        $now = self::now();
        $owner = Str::random(40);
        $record = KeyRecord::processing($key, $fingerprint, $now, $leaseSeconds);
        $entry = self::entry($record, $owner, null);

        if ($this->cache->add(self::PREFIX.$key->hash, $entry, $leaseSeconds)) {
            return new Claimed($record, $owner);
        }

        return $this->locked($key, function () use ($key, $record, $owner, $entry, $now, $leaseSeconds): ClaimResult {
            if ($this->cache->add(self::PREFIX.$key->hash, $entry, $leaseSeconds)) {
                return new Claimed($record, $owner);
            }

            $current = $this->read($key);

            if ($current === null) {
                throw ClaimFailed::afterAttempts(2);
            }

            [$existing, , $result] = $current;

            if ($existing->isLive($now)) {
                return $result instanceof StoredResult
                    ? new Completed($existing, $result)
                    : new InProgress($existing);
            }

            $this->cache->put(self::PREFIX.$key->hash, $entry, $leaseSeconds);

            return new Claimed($record, $owner);
        });
    }

    /**
     * Extend the lease of a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @param int $leaseSeconds The new lease, counted from now.
     * @return bool True when the lease was extended.
     *
     * @throws LockTimeoutException When the transition lock cannot be acquired.
     */
    public function extend(IdempotencyKey $key, string $owner, int $leaseSeconds): bool
    {
        return $this->locked($key, function () use ($key, $owner, $leaseSeconds): bool {
            $record = $this->ownedRecord($key, $owner);

            if (! $record instanceof KeyRecord) {
                return false;
            }

            $extended = $record->withLease(self::now() + $leaseSeconds);

            return $this->cache->put(self::PREFIX.$key->hash, self::entry($extended, $owner, null), $leaseSeconds);
        });
    }

    /**
     * Store the result of a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @param StoredResult $result The result to replay.
     * @param int $ttl Seconds the result is kept.
     * @return bool False when the owner lost the key.
     *
     * @throws LockTimeoutException When the transition lock cannot be acquired.
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool
    {
        return $this->locked($key, function () use ($key, $owner, $result, $ttl): bool {
            $record = $this->ownedRecord($key, $owner);

            if (! $record instanceof KeyRecord) {
                return false;
            }

            $completed = $record->completed($result->status, self::now() + $ttl);

            return $this->cache->put(self::PREFIX.$key->hash, self::entry($completed, $owner, $result), $ttl);
        });
    }

    /**
     * Delete a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     *
     * @return void
     * @throws LockTimeoutException When the transition lock cannot be acquired.
     */
    public function release(IdempotencyKey $key, string $owner): void
    {
        $this->locked($key, function () use ($key, $owner): void {
            if ($this->ownedRecord($key, $owner) instanceof KeyRecord) {
                $this->cache->forget(self::PREFIX.$key->hash);
            }
        });
    }

    /**
     * Delete the key whatever its state.
     *
     * @param IdempotencyKey $key The key to remove.
     * @return bool True when a key existed.
     *
     * @throws LockTimeoutException When the transition lock cannot be acquired.
     */
    public function forget(IdempotencyKey $key): bool
    {
        return $this->locked($key, function () use ($key): bool {
            $existed = $this->read($key) !== null;
            $this->cache->forget(self::PREFIX.$key->hash);

            return $existed;
        });
    }

    /**
     * Refuse to list keys: a cache cannot enumerate its entries reliably.
     *
     * @param KeyFilter|null $filter The criteria.
     * @return iterable<KeyRecord> Never returns.
     *
     * @throws UnsupportedOperation Always.
     */
    public function list(?KeyFilter $filter = null): iterable
    {
        throw UnsupportedOperation::listingOnCache();
    }

    /**
     * Do nothing: the cache expires entries on its own.
     *
     * @return int Always 0.
     */
    public function prune(): int
    {
        return 0;
    }

    /**
     * Run a callback while holding the transition lock of a key.
     *
     * @template TReturn
     *
     * @param IdempotencyKey $key The key to lock.
     * @param Closure(): TReturn $callback The transition.
     * @return TReturn The callback result.
     *
     * @throws LockTimeoutException When the lock cannot be acquired in time.
     */
    private function locked(IdempotencyKey $key, Closure $callback): mixed
    {
        return $this->locks->lock(self::PREFIX.'lock:'.$key->hash, self::LOCK_SECONDS)->block($this->lockWait, $callback);
    }

    /**
     * Return the record of a processing key if $owner holds it.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @return KeyRecord|null The record, or null when the owner does not hold the key.
     */
    private function ownedRecord(IdempotencyKey $key, string $owner): ?KeyRecord
    {
        $current = $this->read($key);

        if ($current === null) {
            return null;
        }

        [$record, $currentOwner] = $current;

        if ($currentOwner !== $owner || $record->state !== KeyState::Processing) {
            return null;
        }

        return $record;
    }

    /**
     * Read and decode the entry of a key.
     *
     * @param IdempotencyKey $key The key.
     * @return array{0: KeyRecord, 1: string, 2: StoredResult|null}|null The record, owner and result, or null when absent or unreadable.
     */
    private function read(IdempotencyKey $key): ?array
    {
        $entry = $this->cache->get(self::PREFIX.$key->hash);

        if (! is_array($entry) || ! is_string($entry['owner'] ?? null) || ! is_array($entry['record'] ?? null)) {
            return null;
        }

        $record = self::recordFrom($entry['record']);

        if (! $record instanceof KeyRecord) {
            return null;
        }

        $result = is_array($entry['result'] ?? null) ? self::resultFrom($entry['result']) : null;

        return [$record, $entry['owner'], $result];
    }

    /**
     * Build the cache entry of a key from scalars only, so it survives cache.serializable_classes.
     *
     * @param KeyRecord $record The record.
     * @param string $owner The owner token.
     * @param StoredResult|null $result The stored result, once completed.
     * @return array<string, mixed> The entry.
     */
    private static function entry(KeyRecord $record, string $owner, ?StoredResult $result): array
    {
        return [
            'owner' => $owner,
            'record' => [
                'hash' => $record->hash,
                'scope_type' => $record->scopeType,
                'scope_id' => $record->scopeId,
                'client_key' => $record->clientKey,
                'method' => $record->method,
                'host' => $record->host,
                'path' => $record->path,
                'fingerprint' => $record->fingerprint,
                'state' => $record->state->value,
                'status' => $record->status,
                'locked_until' => $record->lockedUntil,
                'expires_at' => $record->expiresAt,
                'created_at' => $record->createdAt,
            ],
            'result' => $result instanceof StoredResult
                ? ['status' => $result->status, 'headers' => $result->headers, 'body' => base64_encode($result->body)]
                : null,
        ];
    }

    /**
     * Rebuild a record from its cached scalars.
     *
     * @param array<mixed> $data The cached record.
     * @return KeyRecord|null The record, or null when the entry is malformed.
     */
    private static function recordFrom(array $data): ?KeyRecord
    {
        $state = KeyState::tryFrom(is_string($data['state'] ?? null) ? $data['state'] : '');

        if (
            ! $state instanceof KeyState
            || ! is_string($data['hash'] ?? null) || ! is_string($data['scope_type'] ?? null)
            || ! is_string($data['client_key'] ?? null) || ! is_string($data['method'] ?? null)
            || ! is_string($data['host'] ?? null) || ! is_string($data['path'] ?? null)
            || ! is_string($data['fingerprint'] ?? null)
            || ! is_int($data['expires_at'] ?? null) || ! is_int($data['created_at'] ?? null)
        ) {
            return null;
        }

        return new KeyRecord(
            hash: $data['hash'],
            scopeType: $data['scope_type'],
            scopeId: is_string($data['scope_id'] ?? null) ? $data['scope_id'] : null,
            clientKey: $data['client_key'],
            method: $data['method'],
            host: $data['host'],
            path: $data['path'],
            fingerprint: $data['fingerprint'],
            state: $state,
            status: is_int($data['status'] ?? null) ? $data['status'] : null,
            lockedUntil: is_int($data['locked_until'] ?? null) ? $data['locked_until'] : null,
            expiresAt: $data['expires_at'],
            createdAt: $data['created_at'],
        );
    }

    /**
     * Rebuild a stored result from its cached scalars.
     *
     * @param array<mixed> $data The cached result.
     * @return StoredResult|null The result, or null when the entry is malformed.
     */
    private static function resultFrom(array $data): ?StoredResult
    {
        if (! is_int($data['status'] ?? null) || ! is_array($data['headers'] ?? null) || ! is_string($data['body'] ?? null)) {
            return null;
        }

        return new StoredResult(
            $data['status'],
            StoredResult::headersFrom($data['headers']),
            (string) base64_decode($data['body'], true),
        );
    }

    /**
     * Read the current time.
     *
     * @return int The current Unix timestamp.
     */
    private static function now(): int
    {
        return Date::now()->getTimestamp();
    }
}
