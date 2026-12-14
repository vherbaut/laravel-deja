<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use InvalidArgumentException;

/** Raised when idempotency options given to a route are malformed. */
final class InvalidRouteOptions extends InvalidArgumentException
{
    /**
     * Build the exception with the reason the options were refused.
     *
     * @param string $reason What is wrong with the options.
     * @return self The exception.
     */
    public static function because(string $reason): self
    {
        return new self("Invalid laravel-deja route options: {$reason}");
    }
}
