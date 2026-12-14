<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use JsonException;
use stdClass;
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

/** Stores keys in a SQL table; a unique index on key_hash makes the claim atomic. */
final readonly class DatabaseStore implements IdempotencyStore
{
    private const MAX_ATTEMPTS = 5;

    /**
     * Create the store.
     *
     * @param ConnectionResolverInterface $db The database manager.
     * @param string|null $connection The connection name, or null for the default connection.
     * @param string $table The table name.
     */
    public function __construct(
        private ConnectionResolverInterface $db,
        private ?string $connection,
        private string $table,
    ) {}

    /**
     * Claim the key with an INSERT that ignores conflicts, then read or take over the existing row.
     *
     * @param IdempotencyKey $key The key to claim.
     * @param string $fingerprint The request fingerprint.
     * @param int $leaseSeconds The lease duration.
     * @return ClaimResult Claimed, InProgress or Completed.
     *
     * @throws ClaimFailed When contention never settles.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $now = self::now();
            $owner = Str::random(40);
            $record = KeyRecord::processing($key, $fingerprint, $now, $leaseSeconds);

            if ($this->query()->insertOrIgnore($this->columns($record, $owner, $now)) === 1) {
                return new Claimed($record, $owner);
            }

            $row = $this->find($key);

            if (! $row instanceof stdClass) {
                continue;
            }

            $existing = $this->hydrate($row);

            if ($existing->isLive($now)) {
                return $existing->state === KeyState::Completed
                    ? new Completed($existing, $this->result($row))
                    : new InProgress($existing);
            }

            $takenOver = $this->query()
                ->where('key_hash', $key->hash)
                ->where('expires_at', '<=', $now)
                ->update($this->columns($record, $owner, $now));

            if ($takenOver === 1) {
                return new Claimed($record, $owner);
            }
        }

        throw ClaimFailed::afterAttempts(self::MAX_ATTEMPTS);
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
        $now = self::now();

        return $this->owned($key, $owner)->update([
            'locked_until' => $now + $leaseSeconds,
            'expires_at' => $now + $leaseSeconds,
            'updated_at' => $now,
        ]) === 1;
    }

    /**
     * Store the result of a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @param StoredResult $result The result to replay.
     * @param int $ttl Seconds the result is kept.
     * @return bool False when the owner lost the key.
     * @throws JsonException
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool
    {
        $now = self::now();

        return $this->owned($key, $owner)->update([
            'state' => KeyState::Completed->value,
            'status' => $result->status,
            'headers' => json_encode($result->headers, JSON_THROW_ON_ERROR),
            'body' => base64_encode($result->body),
            'meta' => $result->meta() === [] ? null : json_encode($result->meta(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'locked_until' => null,
            'expires_at' => $now + $ttl,
            'updated_at' => $now,
        ]) === 1;
    }

    /**
     * Delete a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @return void
     */
    public function release(IdempotencyKey $key, string $owner): void
    {
        $this->owned($key, $owner)->delete();
    }

    /**
     * Delete the key whatever its state.
     *
     * @param IdempotencyKey $key The key to remove.
     * @return bool True when a row was deleted.
     */
    public function forget(IdempotencyKey $key): bool
    {
        return $this->query()->where('key_hash', $key->hash)->delete() > 0;
    }

    /**
     * Delete every row matching the filter.
     *
     * @param KeyFilter $filter The criteria.
     * @return int The number of deleted rows.
     */
    public function forgetWhere(KeyFilter $filter): int
    {
        return $this->filtered($filter)->delete();
    }

    /**
     * Stream the matching records that still hold their key, oldest first.
     *
     * @param KeyFilter|null $filter The criteria, or null for every key.
     * @return iterable<KeyRecord> The matching records.
     */
    public function list(?KeyFilter $filter = null): iterable
    {
        $query = $this->filtered($filter ?? new KeyFilter)
            ->where('expires_at', '>', self::now())
            ->select($this->metadataColumns())
            ->orderBy('id');

        foreach ($query->lazyById(500) as $row) {
            yield $this->hydrate($row);
        }
    }

    /**
     * Delete every expired result and every processing claim whose lease has expired.
     *
     * @return int The number of deleted rows.
     */
    public function prune(): int
    {
        return $this->query()->where('expires_at', '<=', self::now())->delete();
    }

    /**
     * Start a query on the keys table.
     *
     * @return Builder The query builder.
     */
    private function query(): Builder
    {
        return $this->db->connection($this->connection)->table($this->table);
    }

    /**
     * Start a query restricted by a filter.
     *
     * @param KeyFilter $filter The criteria.
     * @return Builder The filtered query.
     */
    private function filtered(KeyFilter $filter): Builder
    {
        return $this->query()
            ->when($filter->scopeType !== null, fn (Builder $q): Builder => $q->where('scope_type', $filter->scopeType))
            ->when($filter->scopeId !== null, fn (Builder $q): Builder => $q->where('scope_id', $filter->scopeId))
            ->when($filter->clientKey !== null, fn (Builder $q): Builder => $q->where('client_key', $filter->clientKey))
            ->when($filter->state instanceof KeyState, fn (Builder $q): Builder => $q->where('state', $filter->state?->value));
    }

    /**
     * Scope a query to a processing key held by $owner.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @return Builder The scoped query.
     */
    private function owned(IdempotencyKey $key, string $owner): Builder
    {
        return $this->query()
            ->where('key_hash', $key->hash)
            ->where('owner', $owner)
            ->where('state', KeyState::Processing->value);
    }

    /**
     * Read the row of a key.
     *
     * @param IdempotencyKey $key The key.
     * @return stdClass|null The row, or null when absent.
     */
    private function find(IdempotencyKey $key): ?stdClass
    {
        $row = $this->query()->where('key_hash', $key->hash)->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Build the columns of a fresh processing row.
     *
     * @param KeyRecord $record The processing record.
     * @param string $owner The owner token.
     * @param int $now The current Unix timestamp.
     * @return array<string, int|string|null> The columns.
     */
    private function columns(KeyRecord $record, string $owner, int $now): array
    {
        return [
            'key_hash' => $record->hash,
            'scope_type' => $record->scopeType,
            'scope_id' => $record->scopeId,
            'client_key' => $record->clientKey,
            'method' => $record->method,
            'host' => $record->host,
            'path' => $record->path,
            'fingerprint' => $record->fingerprint,
            'state' => $record->state->value,
            'owner' => $owner,
            'status' => null,
            'headers' => null,
            'body' => null,
            'meta' => null,
            'locked_until' => $record->lockedUntil,
            'expires_at' => $record->expiresAt,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * List the columns needed to build a KeyRecord, without the body.
     *
     * @return list<string> The column names.
     */
    private function metadataColumns(): array
    {
        return [
            'id', 'key_hash', 'scope_type', 'scope_id', 'client_key', 'method', 'host', 'path',
            'fingerprint', 'state', 'status', 'locked_until', 'expires_at', 'created_at',
        ];
    }

    /**
     * Build a KeyRecord from a row.
     *
     * @param stdClass $row The database row.
     * @return KeyRecord The record.
     */
    private function hydrate(stdClass $row): KeyRecord
    {
        return new KeyRecord(
            hash: self::string($row->key_hash),
            scopeType: self::string($row->scope_type),
            scopeId: $row->scope_id === null ? null : self::string($row->scope_id),
            clientKey: self::string($row->client_key),
            method: self::string($row->method),
            host: self::string($row->host),
            path: self::string($row->path),
            fingerprint: self::string($row->fingerprint),
            state: KeyState::from(self::string($row->state)),
            status: $row->status === null ? null : self::int($row->status),
            lockedUntil: $row->locked_until === null ? null : self::int($row->locked_until),
            expiresAt: self::int($row->expires_at),
            createdAt: self::int($row->created_at),
        );
    }

    /**
     * Build the stored result of a completed row.
     *
     * @param stdClass $row The database row.
     * @return StoredResult The result.
     *
     * @throws JsonException When the stored headers are corrupted.
     */
    private function result(stdClass $row): StoredResult
    {
        $headers = json_decode(self::string($row->headers ?? '[]'), true, 16, JSON_THROW_ON_ERROR);
        $meta = json_decode(self::string($row->meta ?? '{}'), true, 64, JSON_THROW_ON_ERROR);

        return StoredResult::withMeta(
            status: self::int($row->status),
            headers: is_array($headers) ? StoredResult::headersFrom($headers) : [],
            body: (string) base64_decode(self::string($row->body ?? ''), true),
            meta: is_array($meta) ? $meta : [],
        );
    }

    /**
     * Cast a database value to string.
     *
     * @param mixed $value The raw value.
     * @return string The string value.
     */
    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Cast a database value to int; some drivers return numeric strings.
     *
     * @param mixed $value The raw value.
     * @return int The integer value.
     */
    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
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
