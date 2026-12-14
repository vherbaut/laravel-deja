<?php

declare(strict_types=1);

use Illuminate\Redis\RedisManager;
use Illuminate\Support\Str;
use Vherbaut\Deja\Stores\RedisStore;
use Vherbaut\Deja\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Feature', 'Concurrency');

/**
 * Skip the test when a service is unreachable, or fail when DEJA_REQUIRE_SERVICES asks for every service.
 *
 * @param string $service The service name, for the message.
 * @param Closure(): mixed $probe Connects to the service, throwing when it is unreachable.
 * @return void
 */
function requireService(string $service, Closure $probe): void
{
    try {
        $probe();
    } catch (Throwable $throwable) {
        if (filter_var(getenv('DEJA_REQUIRE_SERVICES'), FILTER_VALIDATE_BOOLEAN)) {
            throw $throwable;
        }

        test()->markTestSkipped("{$service} is not reachable: {$throwable->getMessage()}");
    }
}

/**
 * Build a redis store on the test server, isolated by a random key prefix.
 *
 * @param string|null $client The Redis client, phpredis when the extension is loaded by default.
 * @return RedisStore The store.
 */
function redisTestStore(?string $client = null): RedisStore
{
    $client ??= extension_loaded('redis') ? 'phpredis' : 'predis';

    if ($client === 'phpredis' && ! extension_loaded('redis')) {
        test()->markTestSkipped('The redis extension is not loaded.');
    }

    config()->set('database.redis.deja_test', [
        'host' => env('DEJA_REDIS_HOST', '127.0.0.1'),
        'port' => env('DEJA_REDIS_PORT', '6379'),
        'database' => env('DEJA_REDIS_DATABASE', '15'),
        'options' => ['prefix' => 'deja_test_'.Str::random(8).':'],
    ]);
    $redis = new RedisManager(app(), $client, config('database.redis'));

    requireService('Redis', fn () => $redis->connection('deja_test')->ping());

    return new RedisStore($redis->connection('deja_test'));
}
