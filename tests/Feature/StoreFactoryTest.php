<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;
use Vherbaut\Deja\Exceptions\UnsafeStore;
use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Stores\CacheStore;
use Vherbaut\Deja\Stores\DatabaseStore;
use Vherbaut\Deja\Stores\RedisStore;
use Vherbaut\Deja\Stores\StoreFactory;
use Vherbaut\Deja\Support\DejaConfig;

it('builds the database store by default', function (): void {
    expect(Deja::store())->toBeInstanceOf(DatabaseStore::class);
});

it('builds the cache store on a store with locks', function (): void {
    config()->set('deja.store', 'cache');
    config()->set('deja.cache_store', 'array');

    expect(app(StoreFactory::class)->make())->toBeInstanceOf(CacheStore::class);
});

it('builds the redis store on the configured connection without connecting', function (): void {
    config()->set('deja.store', 'redis');
    config()->set('deja.redis_connection', 'default');

    expect(app(StoreFactory::class)->make())->toBeInstanceOf(RedisStore::class);
});

it('refuses the array cache store outside tests', function (): void {
    config()->set('deja.store', 'cache');
    config()->set('deja.cache_store', 'array');
    $this->app['env'] = 'production';

    try {
        app(StoreFactory::class)->make();
    } finally {
        $this->app['env'] = 'testing';
    }
})->throws(UnsafeStore::class, 'only lives for one process');

it('warns about the file cache store', function (): void {
    config()->set('deja.store', 'cache');
    config()->set('deja.cache_store', 'file');
    Log::spy();

    app(StoreFactory::class)->make();

    Log::shouldHaveReceived('warning')->once();
});

it('refuses an unknown driver', function (): void {
    config()->set('deja.store', 'mongo');

    app(StoreFactory::class)->make();
})->throws(UnsafeStore::class, 'Unknown laravel-deja store [mongo]');

it('names the configuration value that has the wrong type', function (): void {
    config()->set('deja.lease', '60');

    app(DejaConfig::class)->lease();
})->throws(InvalidConfiguration::class, '[deja.lease] must be a positive integer');
