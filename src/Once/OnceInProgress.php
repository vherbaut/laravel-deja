<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Once;

use RuntimeException;

/** Thrown by Deja::once() when the same key is still running in another process. */
final class OnceInProgress extends RuntimeException
{
    /**
     * Create the exception.
     *
     * @param string $key The once key.
     * @param int $retryAfter Seconds until the running claim expires.
     */
    public function __construct(
        public readonly string $key,
        public readonly int $retryAfter,
    ) {
        parent::__construct("The laravel-deja once key [{$key}] is already running elsewhere. Retry in {$retryAfter} seconds.");
    }
}
