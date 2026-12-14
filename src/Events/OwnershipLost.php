<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;

/** Dispatched when a request finishes after its lease was taken over, so its result is not stored. */
final readonly class OwnershipLost
{
    /**
     * Create the event.
     *
     * @param KeyRecord $record The key, without the stored body.
     */
    public function __construct(
        public KeyRecord $record,
    ) {}
}
