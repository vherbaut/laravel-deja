<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use InvalidArgumentException;

/** Raised when a route asks for a scope that is neither registered nor a ScopeResolver class. */
final class UnknownScope extends InvalidArgumentException
{
    /**
     * Build the exception naming the unknown scope and the registered ones.
     *
     * @param string $name The requested scope.
     * @param list<string> $registered The registered scope names.
     * @return self The exception.
     */
    public static function named(string $name, array $registered): self
    {
        sort($registered);

        return new self(sprintf(
            'Unknown laravel-deja scope [%s]. Registered scopes: %s. Register it with Deja::scope() or pass the class name of a ScopeResolver.',
            $name,
            implode(', ', $registered),
        ));
    }
}
