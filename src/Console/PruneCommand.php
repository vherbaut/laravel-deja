<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Console;

use Illuminate\Console\Command;
use Vherbaut\Deja\Contracts\IdempotencyStore;

/** Deletes expired results and abandoned claims; schedule it daily with the database driver. */
final class PruneCommand extends Command
{
    /** @var string */
    protected $signature = 'deja:prune';

    /** @var string */
    protected $description = 'Delete expired idempotency keys';

    /**
     * Prune the store.
     *
     * @param IdempotencyStore $store The configured store.
     * @return int The exit code.
     */
    public function handle(IdempotencyStore $store): int
    {
        $pruned = $store->prune();

        $this->components->info("Pruned {$pruned} expired ".($pruned === 1 ? 'key' : 'keys').'.');

        return self::SUCCESS;
    }
}
