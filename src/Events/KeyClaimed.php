<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;

/** Dispatched when a request claims a key and starts running. */
final readonly class KeyClaimed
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
