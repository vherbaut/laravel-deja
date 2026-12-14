<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Coordinator;

use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;

/** The key was already completed with the same fingerprint: replay the stored result. */
final readonly class Replayed implements Outcome
{
    /**
     * Create the outcome.
     *
     * @param KeyRecord $record The completed key.
     * @param StoredResult $result The result to replay.
     */
    public function __construct(
        public KeyRecord $record,
        public StoredResult $result,
    ) {}
}
