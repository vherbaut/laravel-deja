<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Feature\Stores\Contract;

use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Testing\IdempotencyStoreContract;
use Vherbaut\Deja\Tests\Fixtures\Extensions\UuidOwnerStore;
use Vherbaut\Deja\Tests\TestCase;

/** Runs the published store contract on a third party store whose owner tokens are uuids. */
final class UuidOwnerStoreContractTest extends TestCase
{
    use IdempotencyStoreContract;

    /**
     * Build a store that hands out uuid owner tokens.
     *
     * @return IdempotencyStore The store.
     */
    protected function makeStore(): IdempotencyStore
    {
        return new UuidOwnerStore;
    }
}
