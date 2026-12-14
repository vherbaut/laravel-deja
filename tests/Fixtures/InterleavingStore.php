<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Vherbaut\Deja\Claims\ClaimResult;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;

/** A store decorator that runs concurrent work right before the next claim, to reproduce races deterministically. */
final class InterleavingStore implements IdempotencyStore
{
    /** @var (Closure(IdempotencyStore, IdempotencyKey, string): void)|null */
    private ?Closure $beforeClaim = null;

    /**
     * Create the decorator.
     *
     * @param IdempotencyStore $inner The real store.
     */
    public function __construct(
        private readonly IdempotencyStore $inner,
    ) {}

    /**
     * Replace the bound store with a decorator around it.
     *
     * @param Application $app The application.
     * @return self The decorator now bound in the container.
     */
    public static function wrap(Application $app): self
    {
        $decorator = new self($app->make(IdempotencyStore::class));
        $app->instance(IdempotencyStore::class, $decorator);

        return $decorator;
    }

    /**
     * Register work to run once, right before the next claim reaches the real store.
     *
     * @param Closure(IdempotencyStore, IdempotencyKey, string): void $callback The concurrent work.
     * @return void
     */
    public function beforeNextClaim(Closure $callback): void
    {
        $this->beforeClaim = $callback;
    }

    /**
     * Run the pending interleaved work, then claim.
     *
     * @param IdempotencyKey $key The key.
     * @param string $fingerprint The fingerprint.
     * @param int $leaseSeconds The lease.
     * @return ClaimResult The claim result of the real store.
     */
    public function claim(IdempotencyKey $key, string $fingerprint, int $leaseSeconds): ClaimResult
    {
        if ($this->beforeClaim instanceof Closure) {
            $callback = $this->beforeClaim;
            $this->beforeClaim = null;
            $callback($this->inner, $key, $fingerprint);
        }

        return $this->inner->claim($key, $fingerprint, $leaseSeconds);
    }

    /**
     * Delegate to the real store.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @param int $leaseSeconds The lease.
     * @return bool The real store answer.
     */
    public function extend(IdempotencyKey $key, string $owner, int $leaseSeconds): bool
    {
        return $this->inner->extend($key, $owner, $leaseSeconds);
    }

    /**
     * Delegate to the real store.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @param StoredResult $result The result.
     * @param int $ttl The ttl.
     * @return bool The real store answer.
     */
    public function complete(IdempotencyKey $key, string $owner, StoredResult $result, int $ttl): bool
    {
        return $this->inner->complete($key, $owner, $result, $ttl);
    }

    /**
     * Delegate to the real store.
     *
     * @param IdempotencyKey $key The key.
     * @param string $owner The owner token.
     * @return void
     */
    public function release(IdempotencyKey $key, string $owner): void
    {
        $this->inner->release($key, $owner);
    }

    /**
     * Delegate to the real store.
     *
     * @param IdempotencyKey $key The key.
     * @return bool The real store answer.
     */
    public function forget(IdempotencyKey $key): bool
    {
        return $this->inner->forget($key);
    }

    /**
     * Delegate to the real store.
     *
     * @param KeyFilter $filter The criteria.
     * @return int The real store answer.
     */
    public function forgetWhere(KeyFilter $filter): int
    {
        return $this->inner->forgetWhere($filter);
    }

    /**
     * Delegate to the real store.
     *
     * @param KeyFilter|null $filter The filter.
     * @return iterable<KeyRecord> The real store answer.
     */
    public function list(?KeyFilter $filter = null): iterable
    {
        return $this->inner->list($filter);
    }

    /**
     * Delegate to the real store.
     *
     * @return int The real store answer.
     */
    public function prune(): int
    {
        return $this->inner->prune();
    }
}
