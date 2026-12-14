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

    /**
     * Tell whether a record matches every criterion of the filter.
     *
     * @param KeyRecord $record The record to check.
     * @return bool True when the record matches.
     */
    public function matches(KeyRecord $record): bool
    {
        return ($this->scopeType === null || $this->scopeType === $record->scopeType)
            && ($this->scopeId === null || $this->scopeId === $record->scopeId)
            && ($this->clientKey === null || $this->clientKey === $record->clientKey)
            && (! $this->state instanceof KeyState || $this->state === $record->state);
    }
}
