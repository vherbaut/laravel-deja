<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Coordinator;

use Throwable;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\NotStorableReason;
use Vherbaut\Deja\Enums\ReleaseReason;

/** What to do with a claimed key once its callback returned: store a result or release the key. */
final readonly class Decision
{
    /**
     * Create a decision; use store() or release().
     *
     * @param StoredResult|null $result The result to store.
     * @param ReleaseReason|null $reason Why the key is released.
     * @param Throwable|null $then An exception to throw once the key is released.
     * @param NotStorableReason|null $notStorable Why the result could not be stored, when that is the reason.
     */
    private function __construct(
        public ?StoredResult $result,
        public ?ReleaseReason $reason,
        public ?Throwable $then,
        public ?NotStorableReason $notStorable = null,
    ) {}

    /**
     * Store the result for replay.
     *
     * @param StoredResult $result The result.
     * @return self The decision.
     */
    public static function store(StoredResult $result): self
    {
        return new self($result, null, null);
    }

    /**
     * Release the key so the client may retry.
     *
     * @param ReleaseReason $reason Why the key is released.
     * @param Throwable|null $then An exception to throw once the key is released.
     * @return self The decision.
     */
    public static function release(ReleaseReason $reason, ?Throwable $then = null): self
    {
        return new self(null, $reason, $then);
    }

    /**
     * Release the key because the result cannot be stored.
     *
     * @param NotStorableReason $why Why the result cannot be stored.
     * @param Throwable|null $then An exception to throw once the key is released.
     * @return self The decision.
     */
    public static function notStorable(NotStorableReason $why, ?Throwable $then = null): self
    {
        return new self(null, ReleaseReason::NotStorable, $then, $why);
    }
}
