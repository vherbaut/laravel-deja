<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Once;

use Closure;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Vherbaut\Deja\Coordinator\Busy;
use Vherbaut\Deja\Coordinator\Coordinator;
use Vherbaut\Deja\Coordinator\Decision;
use Vherbaut\Deja\Coordinator\Executed;
use Vherbaut\Deja\Coordinator\Replayed;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Support\DejaConfig;
use Vherbaut\Deja\Support\JsonValue;

/** Runs a block of code at most once per key and replays its JSON value, outside HTTP. */
final readonly class OnceRunner
{
    private const FINGERPRINT = 'once';

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Create the runner.
     *
     * @param Coordinator $coordinator The coordinator.
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private Coordinator $coordinator,
        private DejaConfig $config,
    ) {}

    /**
     * Run the callback unless the key already ran, and return its value either way.
     *
     * @param string $key The key, such as "invoice:42:send"; 1 to 255 printable ASCII characters.
     * @param Closure(): mixed $callback The work to run once.
     * @param int|null $ttl Seconds the value is replayed, the configured ttl when null.
     * @param int|null $lease Seconds the key is held while the callback runs, the configured lease when null.
     * @return mixed The value of the callback, now or from its first run.
     *
     * @throws InvalidArgumentException When the key is empty, too long or not printable ASCII.
     * @throws OnceInProgress When the key is running elsewhere.
     * @throws UnreplayableValue When the callback returned something JSON cannot hold.
     * @throws JsonException When a stored value cannot be decoded.
     */
    public function run(string $key, Closure $callback, ?int $ttl = null, ?int $lease = null): mixed
    {
        if (preg_match('/^[\x20-\x7E]{1,255}$/', $key) !== 1) {
            throw new InvalidArgumentException('A laravel-deja once key must be 1 to 255 printable ASCII characters.');
        }

        $outcome = $this->coordinator->run(
            key: new IdempotencyKey(new Scope('once', null), 'ONCE', '', '', $key),
            fingerprint: self::FINGERPRINT,
            leaseSeconds: $lease ?? $this->config->lease(),
            ttl: $ttl ?? $this->config->ttl(),
            callback: $callback,
            decide: static fn (mixed $value): Decision => Decision::store(new StoredResult(200, [], self::envelope($value))),
        );

        return match (true) {
            $outcome instanceof Executed => JsonValue::isPlain($outcome->value)
                ? $outcome->value
                : throw new UnreplayableValue($key, get_debug_type($outcome->value)),
            $outcome instanceof Replayed => self::unwrap($key, $outcome->result->body),
            $outcome instanceof Busy => throw new OnceInProgress($key, $outcome->retryAfter),
            default => throw new LogicException('Unexpected once outcome ['.$outcome::class.'].'),
        };
    }

    /**
     * Wrap the value for storage, or record why it cannot be replayed.
     *
     * @param mixed $value The callback value.
     * @return string The stored JSON.
     *
     * @throws JsonException When the value cannot be encoded.
     */
    private static function envelope(mixed $value): string
    {
        $envelope = JsonValue::isPlain($value) ? ['value' => $value] : ['unreplayable' => get_debug_type($value)];

        return json_encode($envelope, self::JSON_FLAGS);
    }

    /**
     * Read a stored value.
     *
     * @param string $key The once key.
     * @param string $body The stored JSON.
     * @return mixed The value.
     *
     * @throws UnreplayableValue When the first run returned something JSON cannot hold.
     * @throws JsonException When the stored JSON is malformed.
     */
    private static function unwrap(string $key, string $body): mixed
    {
        $envelope = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        if (is_array($envelope) && is_string($envelope['unreplayable'] ?? null)) {
            throw new UnreplayableValue($key, $envelope['unreplayable']);
        }

        return is_array($envelope) ? ($envelope['value'] ?? null) : null;
    }
}
