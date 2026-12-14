<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;

/** Dispatched when a result cannot be stored, such as a streamed or file response; the key is released. */
final readonly class NotStorable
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
