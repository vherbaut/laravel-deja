<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Enums\ReleaseReason;

/** Dispatched when a claimed key is released, so the client may retry with the same key. */
final readonly class KeyReleased
{
    /**
     * Create the event.
     *
     * @param KeyRecord $record The released key.
     * @param ReleaseReason $reason Why the key was released.
     */
    public function __construct(
        public KeyRecord $record,
        public ReleaseReason $reason,
    ) {}
}
