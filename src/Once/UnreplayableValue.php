<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Once;

use LogicException;

/** Thrown by Deja::once() when the callback returned a value that cannot be stored as JSON, such as a model. */
final class UnreplayableValue extends LogicException
{
    /**
     * Create the exception.
     *
     * @param string $key The once key.
     * @param string $type The type the callback returned.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $type,
    ) {
        parent::__construct(
            "The laravel-deja once callback for [{$key}] returned [{$type}], which cannot be replayed: return null, a scalar or an array, "
            .'such as the id of a model. The callback ran and will not run again until the key expires or is forgotten.',
        );
    }
}
