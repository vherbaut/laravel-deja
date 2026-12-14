<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Claims;

use Vherbaut\Deja\Data\KeyRecord;

/** Another owner holds a valid lease on the key. */
final readonly class InProgress implements ClaimResult
{
    /**
     * Create an in-progress answer.
     *
     * @param KeyRecord $record The record of the current owner, with the fingerprint recorded at claim time.
     */
    public function __construct(
        private KeyRecord $record,
    ) {}

    /**
     * Return the record of the current owner.
     *
     * @return KeyRecord The key record.
     */
    public function record(): KeyRecord
    {
        return $this->record;
    }

    /**
     * Compute the delay to send in Retry-After.
     *
     * @param int $now The current Unix timestamp.
     * @return int The seconds left on the lease, at least 1.
     */
    public function retryAfter(int $now): int
    {
        return max(1, ($this->record->lockedUntil ?? $now) - $now);
    }
}
