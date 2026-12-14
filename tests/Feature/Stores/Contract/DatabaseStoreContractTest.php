<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Feature\Stores\Contract;

use Illuminate\Database\ConnectionResolverInterface;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Stores\DatabaseStore;
use Vherbaut\Deja\Testing\IdempotencyStoreContract;
use Vherbaut\Deja\Tests\TestCase;

/** Runs the published store contract on the database store, as a driver author would on their own store. */
final class DatabaseStoreContractTest extends TestCase
{
    use IdempotencyStoreContract;

    /**
     * Build a database store on the test connection.
     *
     * @return IdempotencyStore The store.
     */
    protected function makeStore(): IdempotencyStore
    {
        return new DatabaseStore($this->app->make(ConnectionResolverInterface::class), null, 'deja_keys');
    }
}
