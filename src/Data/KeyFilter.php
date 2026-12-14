<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use Vherbaut\Deja\Enums\KeyState;

/** Criteria used to list or forget stored keys. */
final readonly class KeyFilter
{
    /**
     * Create a filter; a null criterion matches everything.
     *
     * @param string|null $scopeType The scope type to match.
     * @param string|null $scopeId The scope identifier to match.
     * @param string|null $clientKey The client key to match.
     * @param KeyState|null $state The state to match.
     */
    public function __construct(
        public ?string $scopeType = null,
        public ?string $scopeId = null,
        public ?string $clientKey = null,
        public ?KeyState $state = null,
    ) {}
}
