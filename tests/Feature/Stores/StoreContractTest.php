<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\Completed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\KeyState;
use Vherbaut\Deja\Exceptions\UnsupportedOperation;
use Vherbaut\Deja\Stores\CacheStore;
use Vherbaut\Deja\Stores\DatabaseStore;
use Vherbaut\Deja\Stores\InMemoryStore;

dataset('stores', [
    'database' => fn (): IdempotencyStore => new DatabaseStore(app(ConnectionResolverInterface::class), null, 'deja_keys'),
    'cache' => fn (): IdempotencyStore => new CacheStore(app(CacheFactory::class)->store('array')),
    'memory' => fn (): IdempotencyStore => new InMemoryStore,
    'redis' => fn (): IdempotencyStore => redisTestStore('phpredis'),
    'redis with predis' => fn (): IdempotencyStore => redisTestStore('predis'),
]);

dataset('listable stores', [
    'database' => fn (): IdempotencyStore => new DatabaseStore(app(ConnectionResolverInterface::class), null, 'deja_keys'),
    'memory' => fn (): IdempotencyStore => new InMemoryStore,
    'redis' => fn (): IdempotencyStore => redisTestStore('phpredis'),
    'redis with predis' => fn (): IdempotencyStore => redisTestStore('predis'),
]);

/**
 * Build a key for the store contract tests.
 *
 * @param string $client The client key.
 * @param string $path The request path.
 * @return IdempotencyKey The key.
 */
function storeKey(string $client = 'client-key', string $path = '/orders'): IdempotencyKey
{
    return new IdempotencyKey(new Scope('user', '1'), 'POST', 'api.test', $path, $client);
}

/**
 * Build a result to complete keys with.
 *
 * @param int $status The status code.
 * @return StoredResult The result.
 */
function storedResult(int $status = 201): StoredResult
{
    return new StoredResult(
        status: $status,
        headers: ['Content-Type' => ['application/json']],
        body: (string) gzencode('{"id":1}'),
        encoding: 'gzip',
        cookies: ['theme=dark; path=/; httponly; samesite=lax'],
        flash: ['status' => 'Saved', 'counts' => [1, 2]],
    );
}

it('claims an absent key with a fresh owner token', function (IdempotencyStore $store): void {
    $claim = $store->claim(storeKey(), 'fp-1', 30);

    expect($claim)->toBeInstanceOf(Claimed::class)
        ->and($claim->owner)->toHaveLength(40)
        ->and($claim->record()->state)->toBe(KeyState::Processing)
        ->and($claim->record()->fingerprint)->toBe('fp-1');
})->with('stores');

it('reports a key in progress with the fingerprint recorded at claim time', function (IdempotencyStore $store): void {
    $store->claim(storeKey(), 'fp-1', 30);

    $second = $store->claim(storeKey(), 'fp-2', 30);

    expect($second)->toBeInstanceOf(InProgress::class)
        ->and($second->record()->fingerprint)->toBe('fp-1')
        ->and($second->retryAfter(now()->getTimestamp()))->toBeGreaterThanOrEqual(29);
})->with('stores');

it('completes a key for its owner and then returns the stored result', function (IdempotencyStore $store): void {
    $claim = $store->claim(storeKey(), 'fp-1', 30);
    assert($claim instanceof Claimed);

    expect($store->complete(storeKey(), $claim->owner, storedResult(), 3600))->toBeTrue();

    $again = $store->claim(storeKey(), 'fp-1', 30);

    expect($again)->toBeInstanceOf(Completed::class)
        ->and($again->result)->toEqual(storedResult())
        ->and($again->record()->fingerprint)->toBe('fp-1')
        ->and($again->record()->status)->toBe(201);
})->with('stores');

it('refuses to complete for another owner', function (IdempotencyStore $store): void {
    $store->claim(storeKey(), 'fp-1', 30);

    expect($store->complete(storeKey(), 'intruder', storedResult(), 3600))->toBeFalse()
        ->and($store->claim(storeKey(), 'fp-1', 30))->toBeInstanceOf(InProgress::class);
})->with('stores');

it('releases a key only for its owner', function (IdempotencyStore $store): void {
    $claim = $store->claim(storeKey(), 'fp-1', 30);
    assert($claim instanceof Claimed);

    $store->release(storeKey(), 'intruder');
    expect($store->claim(storeKey(), 'fp-1', 30))->toBeInstanceOf(InProgress::class);

    $store->release(storeKey(), $claim->owner);
    expect($store->claim(storeKey(), 'fp-2', 30))->toBeInstanceOf(Claimed::class);
})->with('stores');

it('lets a new owner take over an expired lease and refuses the old owner', function (IdempotencyStore $store): void {
    $first = $store->claim(storeKey(), 'fp-1', 10);
    assert($first instanceof Claimed);

    $this->travel(11)->seconds();

    $second = $store->claim(storeKey(), 'fp-1', 10);
    assert($second instanceof Claimed);

    expect($second->owner)->not->toBe($first->owner)
        ->and($store->complete(storeKey(), $first->owner, storedResult(), 3600))->toBeFalse()
        ->and($store->complete(storeKey(), $second->owner, storedResult(), 3600))->toBeTrue();
})->with('stores');

it('extends a lease only for its owner', function (IdempotencyStore $store): void {
    $claim = $store->claim(storeKey(), 'fp-1', 10);
    assert($claim instanceof Claimed);

    expect($store->extend(storeKey(), 'intruder', 60))->toBeFalse()
        ->and($store->extend(storeKey(), $claim->owner, 60))->toBeTrue();

    $this->travel(30)->seconds();

    expect($store->claim(storeKey(), 'fp-1', 10))->toBeInstanceOf(InProgress::class);
})->with('stores');

it('forgets a completed key once its ttl has elapsed', function (IdempotencyStore $store): void {
    $claim = $store->claim(storeKey(), 'fp-1', 30);
    assert($claim instanceof Claimed);
    $store->complete(storeKey(), $claim->owner, storedResult(), 60);

    $this->travel(61)->seconds();

    expect($store->claim(storeKey(), 'fp-2', 30))->toBeInstanceOf(Claimed::class);
})->with('stores');

it('forgets a key on demand', function (IdempotencyStore $store): void {
    $store->claim(storeKey(), 'fp-1', 30);

    expect($store->forget(storeKey()))->toBeTrue()
        ->and($store->forget(storeKey()))->toBeFalse()
        ->and($store->claim(storeKey(), 'fp-1', 30))->toBeInstanceOf(Claimed::class);
})->with('stores');

it('keeps distinct keys apart', function (IdempotencyStore $store): void {
    $store->claim(storeKey(path: '/orders/1'), 'fp-1', 30);

    expect($store->claim(storeKey(path: '/orders/2'), 'fp-1', 30))->toBeInstanceOf(Claimed::class);
})->with('stores');

it('lists live keys only', function (IdempotencyStore $store): void {
    $done = $store->claim(storeKey('done'), 'fp', 30);
    assert($done instanceof Claimed);
    $store->complete(storeKey('done'), $done->owner, storedResult(), 60);
    $store->claim(storeKey('stale'), 'fp', 10);
    $this->travel(20)->seconds();
    $store->claim(storeKey('live'), 'fp', 30);

    $clients = fn (?KeyFilter $filter = null): array => array_map(
        fn (KeyRecord $record): string => $record->clientKey,
        iterator_to_array($store->list($filter), false),
    );

    expect($clients())->toEqualCanonicalizing(['done', 'live'])
        ->and($clients(new KeyFilter(state: KeyState::Completed)))->toBe(['done'])
        ->and($clients(new KeyFilter(scopeType: 'ip')))->toBe([]);
})->with('listable stores');

it('prunes expired keys', function (IdempotencyStore $store): void {
    $store->claim(storeKey('stale'), 'fp', 10);
    $this->travel(20)->seconds();
    $store->claim(storeKey('live'), 'fp', 30);

    expect($store->prune())->toBe(1)
        ->and(iterator_to_array($store->list(), false))->toHaveCount(1);
})->with('listable stores');

it('forgets keys matching a filter', function (IdempotencyStore $store): void {
    $other = new IdempotencyKey(new Scope('user', '2'), 'POST', 'api.test', '/orders', 'other');

    $done = $store->claim(storeKey('done'), 'fp', 30);
    assert($done instanceof Claimed);
    $store->complete(storeKey('done'), $done->owner, storedResult(), 60);
    $store->claim(storeKey('busy'), 'fp', 30);
    $store->claim($other, 'fp', 30);

    expect($store->forgetWhere(new KeyFilter(scopeType: 'user', scopeId: '1', state: KeyState::Completed)))->toBe(1)
        ->and($store->forgetWhere(new KeyFilter(scopeType: 'user', scopeId: '1')))->toBe(1)
        ->and($store->claim($other, 'fp', 30))->toBeInstanceOf(InProgress::class)
        ->and($store->forgetWhere(new KeyFilter))->toBe(1)
        ->and(iterator_to_array($store->list(), false))->toBe([]);
})->with('listable stores');

it('refuses to forget keys by filter from a cache', function (): void {
    $store = new CacheStore(app(CacheFactory::class)->store('array'));

    $store->forgetWhere(new KeyFilter(scopeType: 'user'));
})->throws(UnsupportedOperation::class);

it('survives a cache that refuses to unserialize objects', function (): void {
    config()->set('cache.serializable_classes', false);
    app('cache')->forgetDriver('array');
    $store = new CacheStore(app(CacheFactory::class)->store('array'));

    $claim = $store->claim(storeKey(), 'fp-1', 30);
    assert($claim instanceof Claimed);
    $store->complete(storeKey(), $claim->owner, storedResult(), 3600);

    expect($store->claim(storeKey(), 'fp-1', 30))->toBeInstanceOf(Completed::class);
});

it('refuses to list keys from a cache', function (): void {
    $store = new CacheStore(app(CacheFactory::class)->store('array'));

    iterator_to_array($store->list());
})->throws(UnsupportedOperation::class);
