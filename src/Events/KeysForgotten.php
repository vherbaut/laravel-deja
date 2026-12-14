<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyFilter;

/** Dispatched when deja:forget removed keys, so their requests may run again; useful as an audit trail. */
final readonly class KeysForgotten
{
    /**
     * Create the event.
     *
     * @param KeyFilter $filter The criteria the keys were forgotten by; an empty filter means every key.
     * @param int $count The number of forgotten keys.
     */
    public function __construct(
        public KeyFilter $filter,
        public int $count,
    ) {}
}
