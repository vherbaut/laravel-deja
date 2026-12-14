<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

/** The owner of an idempotency key: a type such as user or ip, and its identifier. */
final readonly class Scope
{
    /**
     * Create a scope.
     *
     * @param string $type The scope name, such as user, ip, global or a registered custom scope.
     * @param string|null $id The identifier inside that scope, null when the scope is shared.
     */
    public function __construct(
        public string $type,
        public ?string $id,
    ) {}
}
