<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Feature\Stores\Contract;

use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Stores\InMemoryStore;
use Vherbaut\Deja\Testing\IdempotencyStoreContract;
use Vherbaut\Deja\Tests\TestCase;

/** Runs the published store contract on the in-memory store. */
final class InMemoryStoreContractTest extends TestCase
{
    use IdempotencyStoreContract;

    /**
     * Build a fresh in-memory store.
     *
     * @return IdempotencyStore The store.
     */
    protected function makeStore(): IdempotencyStore
    {
        return new InMemoryStore;
    }
}
