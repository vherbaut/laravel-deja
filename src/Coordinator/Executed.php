<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Coordinator;

/** The callback ran and returned this value. */
final readonly class Executed implements Outcome
{
    /**
     * Create the outcome.
     *
     * @param mixed $value What the callback returned.
     */
    public function __construct(
        public mixed $value,
    ) {}
}
