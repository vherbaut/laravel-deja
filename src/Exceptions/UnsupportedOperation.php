<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use LogicException;

/** Raised when a store driver cannot perform an operation, such as listing keys from a cache. */
final class UnsupportedOperation extends LogicException
{
    /**
     * Build the exception thrown when the cache driver is asked to list keys.
     *
     * @return self The exception.
     */
    public static function listingOnCache(): self
    {
        return new self('The cache driver cannot list keys. Use the database or redis driver to list or inspect keys.');
    }

    /**
     * Build the exception thrown when the cache driver is asked to forget keys by filter.
     *
     * @return self The exception.
     */
    public static function filteringOnCache(): self
    {
        return new self('The cache driver cannot forget keys by scope or client key. Use the database or redis driver, or let the keys expire.');
    }
}
