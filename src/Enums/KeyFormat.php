<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Enums;

/** The accepted shape of a client idempotency key. */
enum KeyFormat: string
{
    case Any = 'any';
    case Uuid = 'uuid';
}
