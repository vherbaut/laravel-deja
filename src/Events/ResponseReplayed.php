<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;

/** Dispatched when a stored result is replayed instead of running again. */
final readonly class ResponseReplayed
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
