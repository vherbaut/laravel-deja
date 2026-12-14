<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Exceptions;

use LogicException;

/** Raised, when deja.unstorable is "reject", by a route that returns a response that cannot be replayed. */
final class UnstorableResponse extends LogicException
{
    /**
     * Build the exception for a response class.
     *
     * @param string $responseClass The class of the response.
     * @return self The exception.
     */
    public static function of(string $responseClass): self
    {
        return new self("An idempotent route returned a [{$responseClass}], which cannot be stored or replayed. Its key was released.");
    }
}
