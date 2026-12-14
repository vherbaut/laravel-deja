<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Enums;

/** Why a response could not be stored for replay. */
enum NotStorableReason: string
{
    case Stream = 'stream';
    case File = 'file';
    case TooLarge = 'too_large';
}
