<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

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

/** Keeps keys in a PHP array for a single process; meant for tests and Deja::fake(), never for production. */
final class InMemoryStore implements IdempotencyStore
{
    /** @var array<string, array{record: KeyRecord, owner: string, result: StoredResult|null}> */
    private array $entries = [];

    /**
     * Claim the key when it is absent or its lease or result has expired.
     *
     * @param IdempotencyKey $key The key to claim.
     * @param string $fingerprint The request fingerprint.
     * @param int $leaseSeconds The lease duration.
     * @return ClaimResult Claimed, InProgress or Completed.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult
    {
        $now = self::now();
        $current = $this->live($key->hash, $now);

        if ($current !== null) {
            return $current['result'] instanceof StoredResult
                ? new Completed($current['record'], $current['result'])
                : new InProgress($current['record']);
        }

        $owner = Str::random(40);
        $record = KeyRecord::processing($key, $fingerprint, $now, $leaseSeconds);
        $this->entries[$key->hash] = ['record' => $record, 'owner' => $owner, 'result' => null];

        return new Claimed($record, $owner);
    }

    /**
     * Extend the lease of a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @param int $leaseSeconds The new lease, counted from now.
     * @return bool True when the lease was extended.
     */
    public function extend(IdempotencyKey $key, string $owner, int $leaseSeconds): bool
    {
        $record = $this->ownedRecord($key, $owner);

        if (! $record instanceof KeyRecord) {
            return false;
        }

        $this->entries[$key->hash]['record'] = $record->withLease(self::now() + $leaseSeconds);

        return true;
    }

    /**
     * Store the result of a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @param StoredResult $result The result to replay.
     * @param int $ttl Seconds the result is kept.
     * @return bool False when the owner lost the key.
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool
    {
        $record = $this->ownedRecord($key, $owner);

        if (! $record instanceof KeyRecord) {
            return false;
        }

        $this->entries[$key->hash] = [
            'record' => $record->completed($result->status, self::now() + $ttl),
            'owner' => $owner,
            'result' => $result,
        ];

        return true;
    }

    /**
     * Delete a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     *
     * @return void
     */
    public function release(IdempotencyKey $key, string $owner): void
    {
        if ($this->ownedRecord($key, $owner) instanceof KeyRecord) {
            unset($this->entries[$key->hash]);
        }
    }

    /**
     * Delete the key whatever its state.
     *
     * @param IdempotencyKey $key The key to remove.
     * @return bool True when a live key was removed.
     */
    public function forget(IdempotencyKey $key): bool
    {
        $existed = $this->live($key->hash, self::now()) !== null;
        unset($this->entries[$key->hash]);

        return $existed;
    }

    /**
     * Delete every live key matching the filter.
     *
     * @param KeyFilter $filter The criteria.
     * @return int The number of removed keys.
     */
    public function forgetWhere(KeyFilter $filter): int
    {
        $removed = 0;

        foreach ($this->list($filter) as $record) {
            unset($this->entries[$record->hash]);
            $removed++;
        }

        return $removed;
    }

    /**
     * List the live records matching the filter, in claim order.
     *
     * @param KeyFilter|null $filter The criteria, or null for every key.
     * @return list<KeyRecord> The matching records.
     */
    public function list(?KeyFilter $filter = null): array
    {
        $now = self::now();
        $filter ??= new KeyFilter;
        $records = [];

        foreach (array_keys($this->entries) as $hash) {
            $entry = $this->live($hash, $now);

            if ($entry !== null && $filter->matches($entry['record'])) {
                $records[] = $entry['record'];
            }
        }

        return $records;
    }

    /**
     * Drop expired entries.
     *
     * @return int The number of dropped entries.
     */
    public function prune(): int
    {
        $now = self::now();
        $before = count($this->entries);
        $this->entries = array_filter($this->entries, fn (array $entry): bool => $entry['record']->isLive($now));

        return $before - count($this->entries);
    }

    /**
     * Read the stored result of a key, whatever the fingerprint, for test assertions.
     *
     * @param string $hash The key hash.
     * @return StoredResult|null The result, or null when the key is not completed.
     */
    public function result(string $hash): ?StoredResult
    {
        return $this->live($hash, self::now())['result'] ?? null;
    }

    /**
     * Read an entry when it still holds its key.
     *
     * @param string $hash The key hash.
     * @param int $now The current Unix timestamp.
     * @return array{record: KeyRecord, owner: string, result: StoredResult|null}|null The entry, or null when absent or expired.
     */
    private function live(string $hash, int $now): ?array
    {
        $entry = $this->entries[$hash] ?? null;

        return $entry !== null && $entry['record']->isLive($now) ? $entry : null;
    }

    /**
     * Read the record of a processing key held by $owner, even past its lease while nobody took it over.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @return KeyRecord|null The record, or null when the owner lost the key.
     */
    private function ownedRecord(IdempotencyKey $key, string $owner): ?KeyRecord
    {
        $entry = $this->entries[$key->hash] ?? null;

        if ($entry === null || $entry['owner'] !== $owner || $entry['record']->state !== KeyState::Processing) {
            return null;
        }

        return $entry['record'];
    }

    /**
     * Read the current time.
     *
     * @return int The Unix timestamp.
     */
    private static function now(): int
    {
        return Date::now()->getTimestamp();
    }
}
