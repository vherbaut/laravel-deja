<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Testing;

use Illuminate\Support\Facades\Date;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\Completed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;

/**
 * The state machine every store must follow, as PHPUnit tests: use it in a Laravel test case and implement makeStore().
 *
 * Time moves through Date::setTestNow(), so the store must read the application clock, like the built-in stores.
 */
trait IdempotencyStoreContract
{
    /**
     * Build a fresh, empty store.
     *
     * @return IdempotencyStore The store under test.
     */
    abstract protected function makeStore(): IdempotencyStore;

    /**
     * An absent key is claimed with an owner token, never empty and never given twice.
     *
     * @return void
     */
    public function test_it_claims_an_absent_key(): void
    {
        $store = $this->makeStore();
        $first = $store->claim($this->contractKey(), 'fp', 30);
        $second = $store->claim($this->contractKey('/orders/2'), 'fp', 30);

        $this->assertInstanceOf(Claimed::class, $first);
        $this->assertInstanceOf(Claimed::class, $second);
        $this->assertNotSame('', $first->owner);
        $this->assertNotSame($first->owner, $second->owner);
    }

    /**
     * A claimed key is reported in progress with the fingerprint recorded at claim time.
     *
     * @return void
     */
    public function test_it_reports_a_key_in_progress(): void
    {
        $store = $this->makeStore();
        $store->claim($this->contractKey(), 'fp-1', 30);

        $again = $store->claim($this->contractKey(), 'fp-2', 30);

        $this->assertInstanceOf(InProgress::class, $again);
        $this->assertSame('fp-1', $again->record()->fingerprint);
    }

    /**
     * A completed key returns its stored result, metadata included.
     *
     * @return void
     */
    public function test_it_returns_the_stored_result_of_a_completed_key(): void
    {
        $store = $this->makeStore();
        $claim = $this->claimed($store);

        $this->assertTrue($store->complete($this->contractKey(), $claim->owner, $this->contractResult(), 3600));

        $again = $store->claim($this->contractKey(), 'fp', 30);

        $this->assertInstanceOf(Completed::class, $again);
        $this->assertEquals($this->contractResult(), $again->result);
        $this->assertSame(201, $again->record()->status);
    }

    /**
     * Only the owner of a claim may complete it.
     *
     * @return void
     */
    public function test_it_refuses_to_complete_for_another_owner(): void
    {
        $store = $this->makeStore();
        $this->claimed($store);

        $this->assertFalse($store->complete($this->contractKey(), str_repeat('x', 40), $this->contractResult(), 3600));
        $this->assertInstanceOf(InProgress::class, $store->claim($this->contractKey(), 'fp', 30));
    }

    /**
     * Only the owner of a claim may release it, and a released key can be claimed again.
     *
     * @return void
     */
    public function test_it_releases_a_key_only_for_its_owner(): void
    {
        $store = $this->makeStore();
        $claim = $this->claimed($store);

        $store->release($this->contractKey(), str_repeat('x', 40));
        $this->assertInstanceOf(InProgress::class, $store->claim($this->contractKey(), 'fp', 30));

        $store->release($this->contractKey(), $claim->owner);
        $this->assertInstanceOf(Claimed::class, $store->claim($this->contractKey(), 'fp', 30));
    }

    /**
     * An expired lease is taken over by a new owner, and the old owner can no longer complete.
     *
     * @return void
     */
    public function test_it_lets_a_new_owner_take_over_an_expired_lease(): void
    {
        $store = $this->makeStore();
        $old = $this->claimed($store, 10);
        $this->moveClockBy(11);

        $new = $store->claim($this->contractKey(), 'fp', 30);

        $this->assertInstanceOf(Claimed::class, $new);
        $this->assertNotSame($old->owner, $new->owner);
        $this->assertFalse($store->complete($this->contractKey(), $old->owner, $this->contractResult(), 3600));
        $this->assertTrue($store->complete($this->contractKey(), $new->owner, $this->contractResult(), 3600));
    }

    /**
     * Only the owner may extend a lease, which then outlives its first end.
     *
     * @return void
     */
    public function test_it_extends_a_lease_only_for_its_owner(): void
    {
        $store = $this->makeStore();
        $claim = $this->claimed($store, 10);

        $this->assertFalse($store->extend($this->contractKey(), str_repeat('x', 40), 60));
        $this->assertTrue($store->extend($this->contractKey(), $claim->owner, 60));

        $this->moveClockBy(30);
        $this->assertInstanceOf(InProgress::class, $store->claim($this->contractKey(), 'fp', 30));
    }

    /**
     * A stored result is dropped once its ttl has elapsed.
     *
     * @return void
     */
    public function test_it_drops_a_result_once_its_ttl_elapsed(): void
    {
        $store = $this->makeStore();
        $claim = $this->claimed($store);
        $store->complete($this->contractKey(), $claim->owner, $this->contractResult(), 60);
        $this->moveClockBy(61);

        $this->assertInstanceOf(Claimed::class, $store->claim($this->contractKey(), 'fp', 30));
    }

    /**
     * A key is forgotten on demand, whatever its state.
     *
     * @return void
     */
    public function test_it_forgets_a_key_on_demand(): void
    {
        $store = $this->makeStore();
        $this->claimed($store);

        $this->assertTrue($store->forget($this->contractKey()));
        $this->assertInstanceOf(Claimed::class, $store->claim($this->contractKey(), 'fp', 30));
    }

    /**
     * Keys that differ in any part never share a state.
     *
     * @return void
     */
    public function test_it_keeps_distinct_keys_apart(): void
    {
        $store = $this->makeStore();
        $this->claimed($store);

        $this->assertInstanceOf(Claimed::class, $store->claim($this->contractKey('/orders/2'), 'fp', 30));
    }

    /**
     * Build the key used by the contract.
     *
     * @param string $path The request path.
     * @return IdempotencyKey The key.
     */
    private function contractKey(string $path = '/orders/1'): IdempotencyKey
    {
        return new IdempotencyKey(new Scope('user', '1'), 'POST', 'contract.test', $path, 'contract-key');
    }

    /**
     * Build the result used by the contract, with every optional part set.
     *
     * @return StoredResult The result.
     */
    private function contractResult(): StoredResult
    {
        return new StoredResult(201, ['Content-Type' => ['application/json']], "{\"id\":1}\x00", 'gzip', ['a=b; path=/'], ['status' => 'Saved']);
    }

    /**
     * Claim the contract key and check the claim succeeded.
     *
     * @param IdempotencyStore $store The store.
     * @param int $lease The lease in seconds.
     * @return Claimed The claim.
     */
    private function claimed(IdempotencyStore $store, int $lease = 30): Claimed
    {
        $claim = $store->claim($this->contractKey(), 'fp', $lease);
        $this->assertInstanceOf(Claimed::class, $claim);

        return $claim;
    }

    /**
     * Move the application clock forward.
     *
     * @param int $seconds The number of seconds.
     *
     * @return void
     */
    private function moveClockBy(int $seconds): void
    {
        Date::setTestNow(Date::now()->addSeconds($seconds));
    }
}
