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

    /**
     * Build the exception for a bearer token sent to the token scope through a session guard, which cannot read it.
     *
     * @param string $guard The guard the token scope used.
     * @return self The exception.
     */
    public static function bearerTokenOnSessionGuard(string $guard): self
    {
        return new self(
            "laravel-deja's token scope read the [{$guard}] session guard, which cannot see the bearer token of this request. "
            .'Put the route behind auth:sanctum or auth:api, or set deja.scopes.token.guard to your token guard.',
        );
    }
}
