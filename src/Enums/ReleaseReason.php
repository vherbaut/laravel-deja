<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Enums;

/** Why a claimed key was released instead of completed. */
enum ReleaseReason: string
{
    case Status = 'status';
    case NotStorable = 'not_storable';
    case Exception = 'exception';
    case JobUnfinished = 'job_unfinished';
    case Validation = 'validation';
}
