<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Extensions;

use Illuminate\Support\Str;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\ClaimResult;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Stores\InMemoryStore;

/** A third party store whose owner tokens are uuids, not 40 character strings. */
final class UuidOwnerStore implements IdempotencyStore
{
    /** @var array<string, string> The uuid owner given out for each inner owner. */
    private array $owners = [];

    /**
     * Create the store on top of the in-memory store.
     *
     * @param InMemoryStore $inner The store holding the state.
     */
    public function __construct(
        private readonly InMemoryStore $inner = new InMemoryStore,
    ) {}

    /**
     * Claim the key and hand out a uuid owner token.
     *
     * @param IdempotencyKey $key The key.
     * @param string $fingerprint The fingerprint.
     * @param int $leaseSeconds The lease.
     * @return ClaimResult The claim.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult
    {
        $claim = $this->inner->claim($key, $fingerprint, $leaseSeconds);

        if (! $claim instanceof Claimed) {
            return $claim;
        }

        $uuid = (string) Str::uuid();
        $this->owners[$uuid] = $claim->owner;

        return new Claimed($claim->record(), $uuid);
    }

    /**
     * Extend the lease.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner.
     * @param int $leaseSeconds The lease.
     * @return bool Whether the lease was extended.
     */
    public function extend(IdempotencyKey $key, string $owner, int $leaseSeconds): bool
    {
        return $this->inner->extend($key, $this->inner($owner), $leaseSeconds);
    }

    /**
     * Complete the key.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner.
     * @param StoredResult $result The result.
     * @param int $ttl The ttl.
     * @return bool Whether the key was completed.
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool
    {
        return $this->inner->complete($key, $this->inner($owner), $result, $ttl);
    }

    /**
     * Release the key.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner.
     * @return void
     */
    public function release(IdempotencyKey $key, string $owner): void
    {
        $this->inner->release($key, $this->inner($owner));
    }

    /**
     * Forget a key.
     *
     * @param IdempotencyKey $key The key.
     * @return bool Whether a key was forgotten.
     */
    public function forget(IdempotencyKey $key): bool
    {
        return $this->inner->forget($key);
    }

    /**
     * Forget keys by filter.
     *
     * @param KeyFilter $filter The filter.
     * @return int The number of keys forgotten.
     */
    public function forgetWhere(KeyFilter $filter): int
    {
        return $this->inner->forgetWhere($filter);
    }

    /**
     * List live keys.
     *
     * @param KeyFilter|null $filter The filter.
     * @return iterable<KeyRecord> The keys.
     */
    public function list(?KeyFilter $filter = null): iterable
    {
        return $this->inner->list($filter);
    }

    /**
     * Delete expired keys.
     *
     * @return int The number of keys deleted.
     */
    public function prune(): int
    {
        return $this->inner->prune();
    }

    /**
     * Map a uuid owner back to the owner of the inner store.
     *
     * @param string $owner The uuid owner.
     * @return string The inner owner, or the given value when unknown.
     */
    private function inner(string $owner): string
    {
        return $this->owners[$owner] ?? $owner;
    }
}
