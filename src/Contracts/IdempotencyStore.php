<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Vherbaut\Deja\Claims\ClaimResult;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;

/** Persists the idempotency state machine; every transition is atomic and checked against the owner token. */
interface IdempotencyStore
{
    /**
     * Atomically claim the key, or report that it is in progress or completed.
     *
     * @param IdempotencyKey $key The key to claim.
     * @param string $fingerprint The request fingerprint, recorded with the claim.
     * @param int $leaseSeconds How long the claim holds before another caller may take it over.
     * @return ClaimResult Claimed with a new owner token, InProgress, or Completed.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult;

    /**
     * Extend the lease if and only if $owner still holds the key.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token returned by claim().
     * @param int $leaseSeconds The new lease, counted from now.
     * @return bool True when the lease was extended.
     */
    public function extend(IdempotencyKey $key, string $owner, int $leaseSeconds): bool;

    /**
     * Move the key to completed if and only if $owner still holds it.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token returned by claim().
     * @param StoredResult $result The result to replay later.
     * @param int $ttl Seconds the result is kept.
     * @return bool False when the owner lost the key, for example after its lease expired.
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool;

    /**
     * Remove the claim if and only if $owner holds it.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token returned by claim().
     * @return void
     */
    public function release(IdempotencyKey $key, string $owner): void;

    /**
     * Remove the key whatever its state.
     *
     * @param IdempotencyKey $key The key to remove.
     * @return bool True when a key was removed.
     */
    public function forget(IdempotencyKey $key): bool;

    /**
     * Remove every key matching the filter, whatever its state.
     *
     * @param KeyFilter $filter The criteria; an empty filter matches every key.
     * @return int The number of removed keys.
     */
    public function forgetWhere(KeyFilter $filter): int;

    /**
     * List the keys that are still live (processing lease or result not expired), without their bodies.
     *
     * @param KeyFilter|null $filter The criteria, or null for every key.
     * @return iterable<KeyRecord> The matching records.
     */
    public function list(?KeyFilter $filter = null): iterable;

    /**
     * Delete expired results and processing claims whose lease has expired.
     *
     * @return int The number of deleted keys.
     */
    public function prune(): int;
}
