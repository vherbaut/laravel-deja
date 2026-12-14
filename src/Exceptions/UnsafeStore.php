<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use LogicException;

/** Raised when the configured store cannot guarantee atomic claims. */
final class UnsafeStore extends LogicException
{
    /**
     * Build the exception for a cache store that cannot provide atomic locks.
     *
     * @param string $store The cache store class.
     * @return self The exception.
     */
    public static function withoutLocks(string $store): self
    {
        return new self("The cache store [{$store}] does not provide atomic locks, so laravel-deja cannot use it. Use the database or redis driver.");
    }

    /**
     * Build the exception for the array cache store used outside tests.
     *
     * @return self The exception.
     */
    public static function arrayOutsideTests(): self
    {
        return new self('The array cache store only lives for one process, so laravel-deja refuses it outside the testing environment. Use the database or redis driver.');
    }

    /**
     * Build the exception for an unknown store driver.
     *
     * @param string $driver The configured driver.
     * @return self The exception.
     */
    public static function unknownDriver(string $driver): self
    {
        return new self("Unknown laravel-deja store [{$driver}]. Supported stores: database, cache.");
    }
}
