<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Coordinator;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Date;
use LogicException;
use Psr\Log\LoggerInterface;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\Completed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\NotStorableReason;
use Vherbaut\Deja\Enums\ReleaseReason;
use Vherbaut\Deja\Events\FingerprintMismatch;
use Vherbaut\Deja\Events\KeyClaimed;
use Vherbaut\Deja\Events\KeyInProgress;
use Vherbaut\Deja\Events\KeyReleased;
use Vherbaut\Deja\Events\NotStorable;
use Vherbaut\Deja\Events\OwnershipLost;
use Vherbaut\Deja\Events\ResponseReplayed;
use Vherbaut\Deja\Events\ResponseStored;

/** The only orchestrator: claim the key, run the callback, then complete or release it, and dispatch events. */
final readonly class Coordinator
{
    /**
     * Create the coordinator.
     *
     * @param IdempotencyStore $store The store holding the state machine.
     * @param Dispatcher $events The event dispatcher.
     * @param LoggerInterface $logger The logger used for warnings.
     */
    public function __construct(
        private IdempotencyStore $store,
        private Dispatcher $events,
        private LoggerInterface $logger,
    ) {}

    /**
     * Run the callback at most once per key, or tell why it did not run.
     *
     * @template TResult
     *
     * @param IdempotencyKey $key The key to claim.
     * @param string $fingerprint The fingerprint of the request.
     * @param int $leaseSeconds How long the claim is held.
     * @param int $ttl How long a stored result is kept.
     * @param Closure(): TResult $callback The work to protect.
     * @param Closure(TResult): Decision $decide Decides whether the callback result is stored or the key released.
     * @param bool $announceBusy Whether a key in progress dispatches KeyInProgress; false when polling the same key again.
     * @return Outcome Executed, Replayed, Busy or Mismatched.
     *
     * @throws LogicException When the store returns an unknown claim result.
     */
    public function run(
        IdempotencyKey $key,
        string $fingerprint,
        int $leaseSeconds,
        int $ttl,
        Closure $callback,
        Closure $decide,
        bool $announceBusy = true,
    ): Outcome {
        $claim = $this->store->claim($key, $fingerprint, $leaseSeconds);
        $record = $claim->record();

        if (! $claim instanceof Claimed && ! hash_equals($record->fingerprint, $fingerprint)) {
            $this->events->dispatch(new FingerprintMismatch($record, $fingerprint));

            return new Mismatched($record);
        }

        if ($claim instanceof InProgress) {
            if ($announceBusy) {
                $this->events->dispatch(new KeyInProgress($record));
            }

            return new Busy($record, $claim->retryAfter(Date::now()->getTimestamp()));
        }

        if ($claim instanceof Completed) {
            $this->events->dispatch(new ResponseReplayed($record));

            return new Replayed($record, $claim->result);
        }

        if (! $claim instanceof Claimed) {
            throw new LogicException('Unsupported claim result ['.$claim::class.'].');
        }

        $this->events->dispatch(new KeyClaimed($record));

        return $this->execute($key, $claim, $ttl, $callback, $decide);
    }

    /**
     * Run the callback for the owner of the key, and release the key if anything escapes.
     *
     * @template TResult
     *
     * @param IdempotencyKey $key The claimed key.
     * @param Claimed $claim The successful claim.
     * @param int $ttl How long a stored result is kept.
     * @param Closure(): TResult $callback The work to protect.
     * @param Closure(TResult): Decision $decide Decides whether the callback result is stored or the key released.
     * @return Executed The callback result.
     */
    private function execute(IdempotencyKey $key, Claimed $claim, int $ttl, Closure $callback, Closure $decide): Executed
    {
        $settled = false;

        try {
            $value = $callback();
            $decision = $decide($value);
            $settled = true;
        } finally {
            if (! $settled) {
                $this->release($key, $claim, ReleaseReason::Exception);
            }
        }

        if ($decision->result !== null) {
            $this->complete($key, $claim, $decision, $ttl);

            return new Executed($value);
        }

        $this->release($key, $claim, $decision->reason ?? ReleaseReason::Status, $decision->notStorable);

        if ($decision->then !== null) {
            throw $decision->then;
        }

        return new Executed($value);
    }

    /**
     * Store the decided result, or report that the lease was lost meanwhile.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param Claimed $claim The successful claim.
     * @param Decision $decision The decision holding the result.
     * @param int $ttl How long the result is kept.
     * @return void
     */
    private function complete(IdempotencyKey $key, Claimed $claim, Decision $decision, int $ttl): void
    {
        $result = $decision->result;

        if (! $result instanceof StoredResult) {
            return;
        }

        if (! $this->store->complete($key, $claim->owner, $result, $ttl)) {
            $this->logger->warning('laravel-deja could not store a result: its lease expired and another request took the key over.', [
                'method' => $key->method,
                'path' => $key->path,
            ]);
            $this->events->dispatch(new OwnershipLost($claim->record()));

            return;
        }

        $completed = $claim->record()->completed($result->status, Date::now()->getTimestamp() + $ttl);
        $this->events->dispatch(new ResponseStored($completed));
    }

    /**
     * Release the key and dispatch the matching events.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param Claimed $claim The successful claim.
     * @param ReleaseReason $reason Why the key is released.
     * @param NotStorableReason|null $why Why the result could not be stored, when that is the reason.
     * @return void
     */
    private function release(IdempotencyKey $key, Claimed $claim, ReleaseReason $reason, ?NotStorableReason $why = null): void
    {
        $this->store->release($key, $claim->owner);
        $record = $claim->record();

        if ($reason === ReleaseReason::NotStorable) {
            $why ??= NotStorableReason::Stream;
            $this->warnNotStorable($record, $why);
            $this->events->dispatch(new NotStorable($record, $why));
        }

        $this->events->dispatch(new KeyReleased($record, $reason));
    }

    /**
     * Log that a result could not be stored.
     *
     * @param KeyRecord $record The released key.
     * @param NotStorableReason $why Why the result cannot be stored.
     * @return void
     */
    private function warnNotStorable(KeyRecord $record, NotStorableReason $why): void
    {
        $this->logger->warning('laravel-deja released a key because its result cannot be stored: streamed, file or too large response.', [
            'method' => $record->method,
            'path' => $record->path,
            'reason' => $why->value,
        ]);
    }
}
