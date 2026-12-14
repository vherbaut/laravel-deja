<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Claims;

use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;

/** The key already holds a stored result that can be replayed. */
final readonly class Completed implements ClaimResult
{
    /**
     * Create a completed answer.
     *
     * @param KeyRecord $record The completed record.
     * @param StoredResult $result The result to replay.
     */
    public function __construct(
        private KeyRecord $record,
        public StoredResult $result,
    ) {}

    /**
     * Return the completed record.
     *
     * @return KeyRecord The key record.
     */
    public function record(): KeyRecord
    {
        return $this->record;
    }
}
