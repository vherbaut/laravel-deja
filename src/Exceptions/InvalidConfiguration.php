<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use InvalidArgumentException;

/** Raised when a deja configuration value has the wrong type or an unsupported value. */
final class InvalidConfiguration extends InvalidArgumentException
{
    /**
     * Build the exception for a configuration key.
     *
     * @param string $key The key under "deja".
     * @param string $expected A description of the expected value.
     * @return self The exception.
     */
    public static function forKey(string $key, string $expected): self
    {
        return new self("The configuration value [deja.{$key}] must be {$expected}.");
    }
}
