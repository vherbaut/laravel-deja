<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Enums;

/** The stored states of an idempotency key; an absent key has no state. */
enum KeyState: string
{
    case Processing = 'processing';
    case Completed = 'completed';
}
