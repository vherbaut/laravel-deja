<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Claims;

use Vherbaut\Deja\Data\KeyRecord;

/** The caller now owns the key and must complete or release it. */
final readonly class Claimed implements ClaimResult
{
    /**
     * Create a successful claim.
     *
     * @param KeyRecord $record The processing record.
     * @param string $owner The owner token required by every later transition.
     */
    public function __construct(
        private KeyRecord $record,
        public string $owner,
    ) {}

    /**
     * Return the processing record.
     *
     * @return KeyRecord The key record.
     */
    public function record(): KeyRecord
    {
        return $this->record;
    }
}
