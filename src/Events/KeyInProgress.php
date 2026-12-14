<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;

/** Dispatched when a request finds its key held by another request. */
final readonly class KeyInProgress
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
