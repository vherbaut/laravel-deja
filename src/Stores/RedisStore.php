<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use JsonException;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\ClaimResult;
use Vherbaut\Deja\Claims\Completed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Exceptions\ClaimFailed;

/**
 * Stores each key in a Redis hash and runs every transition as a Lua script, so a claim is one atomic step.
 *
 * Every command goes through EVAL: values never pass through the client serializer or compression options,
 * and phpredis and predis behave the same. Keys are listed through a sorted set index scored by expiry.
 */
final readonly class RedisStore implements IdempotencyStore
{
    private const PREFIX = 'deja:';

    private const INDEX = 'deja:index';

    private const PAGE = 500;

    /** Seconds an expired key stays in the index, so deja:prune can still find it on a skewed clock. */
    private const INDEX_GRACE = 3600;

    /**
     * Create the store on a Redis connection.
     *
     * @param Connection $redis The Redis connection.
     */
    public function __construct(
        private Connection $redis,
    ) {}

    /**
     * Claim the key in one script: absent or expired keys are claimed, live keys are reported.
     *
     * @param IdempotencyKey $key The key to claim.
     * @param string $fingerprint The request fingerprint.
     * @param int $leaseSeconds The lease duration.
     * @return ClaimResult Claimed, InProgress or Completed.
     *
     * @throws ClaimFailed When Redis returns neither a claim nor a readable entry.
     * @throws JsonException When the record cannot be encoded.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult
    {
        $now = self::now();
        $owner = Str::random(40);
        $record = KeyRecord::processing($key, $fingerprint, $now, $leaseSeconds);

        $reply = $this->script(RedisScripts::CLAIM, self::PREFIX.$key->hash, $now, $owner, $record->expiresAt, self::json($record->toArray()), $leaseSeconds);

        if ($reply === 1) {
            $this->index($record);

            return new Claimed($record, $owner);
        }

        [$existing, $result] = (is_array($reply) ? self::decode($reply) : null) ?? throw ClaimFailed::unreadableReply('redis');

        return $result instanceof StoredResult
            ? new Completed($existing, $result)
            : new InProgress($existing);
    }

    /**
     * Extend the lease of a processing key held by $owner.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $owner The owner token.
     * @param int $leaseSeconds The new lease, counted from now.
     * @return bool True when the lease was extended.
     *
     * @throws JsonException When the record cannot be encoded.
     */
    public function extend(IdempotencyKey $key, string $owner, int $leaseSeconds): bool
    {
        $record = $this->read($key->hash, includeExpired: true)[0] ?? null;

        if (! $record instanceof KeyRecord) {
            return false;
        }

        $extended = $record->withLease(self::now() + $leaseSeconds);

        return $this->transition($key, $owner, $extended, null, $leaseSeconds);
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
     * @throws JsonException When the record or result cannot be encoded.
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool
    {
        $record = $this->read($key->hash, includeExpired: true)[0] ?? null;

        if (! $record instanceof KeyRecord) {
            return false;
        }

        $completed = $record->completed($result->status, self::now() + $ttl);

        return $this->transition($key, $owner, $completed, $result, $ttl);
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
        if ($this->script(RedisScripts::RELEASE, self::PREFIX.$key->hash, $owner) === 1) {
            $this->unindex($key->hash);
        }
    }

    /**
     * Delete the key whatever its state.
     *
     * @param IdempotencyKey $key The key to remove.
     * @return bool True when a key was removed.
     */
    public function forget(IdempotencyKey $key): bool
    {
        $removed = $this->script(RedisScripts::FORGET, self::PREFIX.$key->hash) === 1;
        $this->unindex($key->hash);

        return $removed;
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

        foreach (iterator_to_array($this->list($filter), false) as $record) {
            if ($this->script(RedisScripts::FORGET, self::PREFIX.$record->hash) === 1) {
                $removed++;
            }

            $this->unindex($record->hash);
        }

        return $removed;
    }

    /**
     * Stream the live records matching the filter, soonest expiry first.
     *
     * @param KeyFilter|null $filter The criteria, or null for every key.
     * @return iterable<KeyRecord> The matching records.
     */
    public function list(?KeyFilter $filter = null): iterable
    {
        $filter ??= new KeyFilter;
        $min = '('.self::now();

        for ($offset = 0; ; $offset += self::PAGE) {
            $hashes = $this->script(RedisScripts::INDEX_RANGE, self::INDEX, $min, '+inf', $offset, self::PAGE);

            if (! is_array($hashes) || $hashes === []) {
                return;
            }

            foreach ($hashes as $hash) {
                $record = is_string($hash) ? ($this->read($hash)[0] ?? null) : null;

                if ($record instanceof KeyRecord && $filter->matches($record)) {
                    yield $record;
                }
            }
        }
    }

    /**
     * Delete keys whose expiry has passed on the application clock and trim the index.
     *
     * Redis already drops expired keys by itself; this only catches keys the application clock considers expired first.
     *
     * @return int The number of deleted keys.
     */
    public function prune(): int
    {
        $now = self::now();
        $deleted = 0;

        do {
            $hashes = $this->script(RedisScripts::INDEX_RANGE, self::INDEX, '-inf', $now, 0, self::PAGE);
            $hashes = is_array($hashes) ? array_filter($hashes, is_string(...)) : [];

            foreach ($hashes as $hash) {
                if ($this->script(RedisScripts::PRUNE_KEY, self::PREFIX.$hash, $now) === 1) {
                    $deleted++;
                }

                $this->unindex($hash);
            }
        } while (count($hashes) === self::PAGE);

        $this->script(RedisScripts::INDEX_TRIM, self::INDEX, $now);

        return $deleted;
    }

    /**
     * Apply a transition guarded on the owner and record the new expiry in the index.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @param KeyRecord $record The new record.
     * @param StoredResult|null $result The result, when completing.
     * @param int $seconds The Redis expiry of the key.
     * @return bool True when the owner still held the key.
     *
     * @throws JsonException When the record or result cannot be encoded.
     */
    private function transition(IdempotencyKey $key, string $owner, KeyRecord $record, ?StoredResult $result, int $seconds): bool
    {
        $applied = $this->script(
            RedisScripts::TRANSITION,
            self::PREFIX.$key->hash,
            $owner,
            $record->state->value,
            $record->expiresAt,
            self::json($record->toArray()),
            $result instanceof StoredResult ? self::json($result->toArray()) : '',
            $seconds,
        ) === 1;

        if ($applied) {
            $this->index($record);
        }

        return $applied;
    }

    /**
     * Read the record and result of a key.
     *
     * @param string $hash The key hash.
     * @param bool $includeExpired Whether to read a key the application clock considers expired.
     * @return array{0: KeyRecord, 1: StoredResult|null}|null The record and result, or null when absent.
     */
    private function read(string $hash, bool $includeExpired = false): ?array
    {
        $now = $includeExpired ? PHP_INT_MIN : self::now();
        $reply = $this->script(RedisScripts::READ, self::PREFIX.$hash, $now);

        return is_array($reply) ? self::decode($reply) : null;
    }

    /**
     * Record the expiry of a key in the index used to list and prune keys.
     *
     * @param KeyRecord $record The record.
     *
     * @return void
     */
    private function index(KeyRecord $record): void
    {
        $this->script(RedisScripts::INDEX_ADD, self::INDEX, $record->expiresAt, $record->hash, self::now() - self::INDEX_GRACE);
    }

    /**
     * Remove a key from the index.
     *
     * @param string $hash The key hash.
     *
     * @return void
     */
    private function unindex(string $hash): void
    {
        $this->script(RedisScripts::INDEX_REMOVE, self::INDEX, $hash);
    }

    /**
     * Run a script on a single key.
     *
     * @param string $script The Lua source.
     * @param string $key The Redis key, prefixed by the connection.
     * @param int|string ...$arguments The script arguments.
     * @return mixed The script reply.
     */
    private function script(string $script, string $key, int|string ...$arguments): mixed
    {
        $arguments = array_map(strval(...), $arguments);

        if ($this->redis instanceof PhpRedisConnection) {
            return $this->redis->eval($script, 1, $key, ...$arguments);
        }

        return $this->redis->command('eval', [$script, 1, $key, ...$arguments]);
    }

    /**
     * Decode the {record, result} pair returned by a script.
     *
     * @param array<mixed> $reply The script reply.
     * @return array{0: KeyRecord, 1: StoredResult|null}|null The record and result, or null when malformed.
     */
    private static function decode(array $reply): ?array
    {
        $record = is_string($reply[0] ?? null) ? json_decode($reply[0], true) : null;
        $record = is_array($record) ? KeyRecord::fromArray($record) : null;

        if (! $record instanceof KeyRecord) {
            return null;
        }

        $result = is_string($reply[1] ?? null) ? json_decode($reply[1], true) : null;

        return [$record, is_array($result) ? StoredResult::fromArray($result) : null];
    }

    /**
     * Encode a value as JSON.
     *
     * @param array<mixed> $value The value.
     * @return string The JSON text.
     *
     * @throws JsonException When the value cannot be encoded.
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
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
