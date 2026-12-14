<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Enums\KeyState;
use Vherbaut\Deja\Exceptions\UnsupportedOperation;

/** Lists the live idempotency keys, filtered by scope, client key or state. */
final class ListCommand extends Command
{
    /** @var string */
    protected $signature = 'deja:list
        {--scope= : Only keys of this scope type, such as user, token or ip}
        {--id= : Only keys of this scope identifier}
        {--key= : Only keys with this client key}
        {--state= : Only "processing" or "completed" keys}
        {--json : Print the keys as JSON}';

    /** @var string */
    protected $description = 'List the live idempotency keys';

    /**
     * Print the matching keys.
     *
     * @param IdempotencyStore $store The configured store.
     * @return int The exit code.
     */
    public function handle(IdempotencyStore $store): int
    {
        $state = $this->option('state');
        $keyState = is_string($state) ? KeyState::tryFrom($state) : null;

        if (is_string($state) && ! $keyState instanceof KeyState) {
            $this->components->error('The state must be "processing" or "completed".');

            return self::FAILURE;
        }

        $filter = new KeyFilter(
            scopeType: self::stringOption($this->option('scope')),
            scopeId: self::stringOption($this->option('id')),
            clientKey: self::stringOption($this->option('key')),
            state: $keyState,
        );

        try {
            $records = array_map(self::row(...), iterator_to_array($store->list($filter), false));
        } catch (UnsupportedOperation $unsupportedOperation) {
            $this->components->error($unsupportedOperation->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Scope', 'Id', 'Client key', 'Method', 'Host', 'Path', 'State', 'Status', 'Expires at'],
            array_map(array_values(...), $records),
        );
        $this->components->info(count($records).' '.(count($records) === 1 ? 'key' : 'keys').'.');

        return self::SUCCESS;
    }

    /**
     * Describe a record for display.
     *
     * @param KeyRecord $record The record.
     * @return array<string, int|string|null> The displayed fields.
     */
    private static function row(KeyRecord $record): array
    {
        return [
            'scope_type' => $record->scopeType,
            'scope_id' => $record->scopeId,
            'client_key' => $record->clientKey,
            'method' => $record->method,
            'host' => $record->host,
            'path' => $record->path,
            'state' => $record->state->value,
            'status' => $record->status,
            'expires_at' => Date::createFromTimestamp($record->expiresAt)->toIso8601String(),
        ];
    }

    /**
     * Read a string option, treating an empty value as absent.
     *
     * @param mixed $value The option value.
     * @return string|null The value, or null when absent.
     */
    private static function stringOption(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
