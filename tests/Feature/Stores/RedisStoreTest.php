<?php

declare(strict_types=1);

use Illuminate\Redis\Connections\Connection;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Exceptions\ClaimFailed;
use Vherbaut\Deja\Stores\RedisStore;

/**
 * Build a key for the redis store tests.
 *
 * @return IdempotencyKey The key.
 */
function redisKey(): IdempotencyKey
{
    return new IdempotencyKey(new Scope('user', '1'), 'POST', 'api.test', '/orders', 'client-key');
}

it('lets Redis expire a claim with its lease and a result with its ttl', function (): void {
    $store = redisTestStore();
    $redis = app('redis')->connection('deja_test');

    $claim = $store->claim(redisKey(), 'fp', 30);
    assert($claim instanceof Claimed);

    expect($redis->ttl('deja:'.redisKey()->hash))->toBeBetween(29, 30);

    $store->complete(redisKey(), $claim->owner, new StoredResult(201, [], 'ok'), 600);

    expect($redis->ttl('deja:'.redisKey()->hash))->toBeBetween(599, 600);
});

it('keeps binary bodies intact', function (): void {
    $store = redisTestStore();
    $claim = $store->claim(redisKey(), 'fp', 30);
    assert($claim instanceof Claimed);
    $result = new StoredResult(200, ['Content-Type' => ['application/octet-stream']], random_bytes(64));

    $store->complete(redisKey(), $claim->owner, $result, 600);

    expect($store->claim(redisKey(), 'fp', 30)->result)->toEqual($result);
});

it('refuses to treat an unexpected reply as a claim', function (): void {
    $redis = Mockery::mock(Connection::class);
    $redis->shouldReceive('command')->with('eval', Mockery::type('array'))->andReturn(false);

    (new RedisStore($redis))->claim(redisKey(), 'fp', 30);
})->throws(ClaimFailed::class);
