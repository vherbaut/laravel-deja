<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Enums;

/** What to do with a response that cannot be stored, such as a stream or a file. */
enum UnstorableStrategy: string
{
    case Release = 'release';
    case Reject = 'reject';
}
