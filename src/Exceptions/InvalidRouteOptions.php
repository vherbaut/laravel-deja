<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use InvalidArgumentException;

/** Raised when idempotency options given to a route are malformed. */
final class InvalidRouteOptions extends InvalidArgumentException
{
    public static function because(string $reason): self
    {
        return new self("Invalid laravel-deja route options: {$reason}");
    }
}
