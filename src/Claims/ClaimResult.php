<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Claims;

use Vherbaut\Deja\Data\KeyRecord;

/** The answer of an atomic claim: Claimed, InProgress or Completed. */
interface ClaimResult
{
    /**
     * Return the record of the key as the store saw it during the claim.
     *
     * @return KeyRecord The key record, without body.
     */
    public function record(): KeyRecord;
}
