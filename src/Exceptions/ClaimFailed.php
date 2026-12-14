<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use RuntimeException;

/** Raised when a store cannot settle a claim after repeated contention. */
final class ClaimFailed extends RuntimeException
{
    /**
     * Build the exception after the given number of attempts.
     *
     * @param int $attempts How many times the claim was tried.
     * @return self The exception.
     */
    public static function afterAttempts(int $attempts): self
    {
        return new self("laravel-deja could not claim the key after {$attempts} attempts.");
    }
}
