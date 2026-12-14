<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Events\KeysForgotten;
use Vherbaut\Deja\Exceptions\UnsupportedOperation;

/** Forgets idempotency keys by client key, by scope, or all of them, so clients may retry with the same key. */
final class ForgetCommand extends Command
{
    /** @var string */
    protected $signature = 'deja:forget
        {--key= : Forget this client key, in every scope unless --scope is given}
        {--scope= : Forget the keys of this scope type}
        {--id= : With --scope, forget the keys of this scope identifier only}
        {--all : Forget every key}
        {--force : Do not ask for confirmation}';

    /** @var string */
    protected $description = 'Forget idempotency keys so they can be used again';

    /**
     * Forget the matching keys after confirmation.
     *
     * @param IdempotencyStore $store The configured store.
     * @param Dispatcher $events The event dispatcher.
     * @return int The exit code.
     */
    public function handle(IdempotencyStore $store, Dispatcher $events): int
    {
        $key = self::stringOption($this->option('key'));
        $scope = self::stringOption($this->option('scope'));
        $id = self::stringOption($this->option('id'));

        if ($id !== null && $scope === null) {
            $this->components->error('The --id option needs --scope.');

            return self::FAILURE;
        }

        if ($key === null && $scope === null && ! $this->option('all')) {
            $this->components->error('Give --key, --scope or --all.');

            return self::FAILURE;
        }

        $question = $key === null && $scope === null
            ? 'Forget every key?'
            : 'Forget the keys matching '.self::describe($key, $scope, $id).'?';

        if (! $this->option('force') && ! $this->confirm($question)) {
            return self::FAILURE;
        }

        try {
            $filter = new KeyFilter(scopeType: $scope, scopeId: $id, clientKey: $key);
            $forgotten = $store->forgetWhere($filter);
        } catch (UnsupportedOperation $unsupportedOperation) {
            $this->components->error($unsupportedOperation->getMessage());

            return self::FAILURE;
        }

        $events->dispatch(new KeysForgotten($filter, $forgotten));
        $this->components->info("Forgot {$forgotten} ".($forgotten === 1 ? 'key' : 'keys').'.');

        return self::SUCCESS;
    }

    /**
     * Describe the filter in the confirmation question.
     *
     * @param string|null $key The client key.
     * @param string|null $scope The scope type.
     * @param string|null $id The scope identifier.
     * @return string The description.
     */
    private static function describe(?string $key, ?string $scope, ?string $id): string
    {
        return implode(', ', array_filter([
            $key === null ? null : "key {$key}",
            $scope === null ? null : "scope {$scope}",
            $id === null ? null : "id {$id}",
        ]));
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
