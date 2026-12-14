<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Coordinator;

use Vherbaut\Deja\Data\KeyRecord;

/** Another caller holds the key with the same fingerprint: retry later. */
final readonly class Busy implements Outcome
{
    /**
     * Create the outcome.
     *
     * @param KeyRecord $record The key held by the other caller.
     * @param int $retryAfter Seconds left on its lease, at least 1.
     */
    public function __construct(
        public KeyRecord $record,
        public int $retryAfter,
    ) {}
}
