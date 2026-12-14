<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Coordinator;

use Vherbaut\Deja\Data\KeyRecord;

/** The key is in progress or completed with a different fingerprint. */
final readonly class Mismatched implements Outcome
{
    /**
     * Create the outcome.
     *
     * @param KeyRecord $record The stored key.
     */
    public function __construct(
        public KeyRecord $record,
    ) {}
}
