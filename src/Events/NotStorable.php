<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Enums\NotStorableReason;

/** Dispatched when a result cannot be stored, such as a streamed, file or oversized response; the key is released. */
final readonly class NotStorable
{
    /**
     * Create the event.
     *
     * @param KeyRecord $record The key, without the stored body.
     * @param NotStorableReason $reason Why the result cannot be stored.
     */
    public function __construct(
        public KeyRecord $record,
        public NotStorableReason $reason = NotStorableReason::Stream,
    ) {}
}
