<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

/** The owner of an idempotency key: a type such as user or ip, and its identifier. */
final readonly class Scope
{
    public function __construct(
        public string $type,
        public ?string $id,
    ) {}
}
