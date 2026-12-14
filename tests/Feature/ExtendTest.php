<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Exceptions\UnsafeStore;
use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Stores\InMemoryStore;

it('builds a store driver added with Deja::extend()', function (): void {
    $store = new InMemoryStore;
    Deja::extend('memory', fn (Container $app): IdempotencyStore => $store);
    config()->set('deja.store', 'memory');

    expect(Deja::store())->toBe($store)
        ->and(app(IdempotencyStore::class))->toBe($store);
});

it('rebuilds the store when a driver is added after it was resolved', function (): void {
    config()->set('deja.store', 'memory');
    Deja::extend('memory', fn (): IdempotencyStore => new InMemoryStore);
    Deja::store();
    $replacement = new InMemoryStore;

    Deja::extend('memory', fn (): IdempotencyStore => $replacement);

    expect(Deja::store())->toBe($replacement);
});

it('refuses a driver that does not build a store', function (): void {
    Deja::extend('broken', fn (): stdClass => new stdClass);
    config()->set('deja.store', 'broken');

    Deja::store();
})->throws(UnsafeStore::class, 'driver [broken] must return');

it('lists every way to get a store when the driver is unknown', function (): void {
    config()->set('deja.store', 'dynamo');

    Deja::store();
})->throws(UnsafeStore::class, 'Supported stores: database, redis, cache, or a driver added with Deja::extend().');
