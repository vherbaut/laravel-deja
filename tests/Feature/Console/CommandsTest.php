<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Events\KeysForgotten;
use Vherbaut\Deja\Facades\Deja;

/**
 * Claim a key in the configured store, completed when asked.
 *
 * @param string $client The client key.
 * @param string $user The user identifier of the scope.
 * @param bool $complete Whether to complete the key.
 * @param int $lease The lease in seconds.
 * @return IdempotencyKey The key.
 */
function seedKey(string $client, string $user = '1', bool $complete = true, int $lease = 30): IdempotencyKey
{
    $key = new IdempotencyKey(new Scope('user', $user), 'POST', 'api.test', "/orders/{$client}", $client);
    $claim = app(IdempotencyStore::class)->claim($key, 'fp', $lease);
    assert($claim instanceof Claimed);

    if ($complete) {
        app(IdempotencyStore::class)->complete($key, $claim->owner, new StoredResult(201, [], 'ok'), 3600);
    }

    return $key;
}

it('lists live keys with their scope, route and state', function (): void {
    seedKey('alpha');
    seedKey('beta', '2', complete: false);

    // One expectation per output line: Laravel 11 and 12 match each line once.
    $this->artisan('deja:list')
        ->expectsOutputToContain('/orders/alpha')
        ->expectsOutputToContain('processing')
        ->expectsOutputToContain('2 keys')
        ->assertSuccessful();
});

it('filters the listed keys', function (): void {
    seedKey('alpha');
    seedKey('beta', '2', complete: false);

    $this->artisan('deja:list', ['--scope' => 'user', '--id' => '2', '--state' => 'processing'])
        ->expectsOutputToContain('beta')
        ->doesntExpectOutputToContain('alpha')
        ->assertSuccessful();
});

it('lists keys as JSON', function (): void {
    seedKey('alpha');

    $this->artisan('deja:list', ['--json' => true])
        ->expectsOutputToContain('"client_key": "alpha"')
        ->assertSuccessful();
});

it('refuses an unknown state', function (): void {
    $this->artisan('deja:list', ['--state' => 'done'])->assertFailed();
});

it('explains that the cache driver cannot list keys', function (): void {
    config()->set('deja.store', 'cache');
    config()->set('deja.cache_store', 'array');
    app()->forgetInstance(IdempotencyStore::class);

    $this->artisan('deja:list')->expectsOutputToContain('cannot list keys')->assertFailed();
});

it('forgets the keys of a scope after confirmation', function (): void {
    seedKey('alpha');
    seedKey('beta', '2');

    $this->artisan('deja:forget', ['--scope' => 'user', '--id' => '1'])
        ->expectsConfirmation('Forget the keys matching scope user, id 1?', 'yes')
        ->expectsOutputToContain('Forgot 1 key.')
        ->assertSuccessful();

    expect(iterator_to_array(Deja::store()->list(), false))->toHaveCount(1);
});

it('forgets a client key in every scope without asking when forced', function (): void {
    seedKey('alpha');
    seedKey('alpha', '2');
    seedKey('beta');

    $this->artisan('deja:forget', ['--key' => 'alpha', '--force' => true])
        ->expectsOutputToContain('Forgot 2 keys.')
        ->assertSuccessful();
});

it('keeps the keys when the confirmation is declined', function (): void {
    seedKey('alpha');

    $this->artisan('deja:forget', ['--all' => true])
        ->expectsConfirmation('Forget every key?', 'no')
        ->assertFailed();

    expect(iterator_to_array(Deja::store()->list(), false))->toHaveCount(1);
});

it('asks for a filter before forgetting anything', function (array $options): void {
    $this->artisan('deja:forget', $options)->assertFailed();
})->with([
    'nothing' => [[]],
    'an id without a scope' => [['--id' => '1']],
]);

it('prunes expired keys', function (): void {
    seedKey('stale', complete: false, lease: 10);
    $this->travel(20)->seconds();
    seedKey('live');

    $this->artisan('deja:prune')->expectsOutputToContain('Pruned 1 expired key.')->assertSuccessful();
});

it('dispatches an audit event with the filter and the count', function (): void {
    Event::fake([KeysForgotten::class]);
    seedKey('alpha');
    seedKey('alpha', '2');

    $this->artisan('deja:forget', ['--key' => 'alpha', '--force' => true])->assertSuccessful();

    Event::assertDispatched(KeysForgotten::class, fn (KeysForgotten $event): bool => $event->count === 2
        && $event->filter->clientKey === 'alpha'
        && $event->filter->scopeType === null);
});

it('dispatches nothing when the confirmation is declined', function (): void {
    Event::fake([KeysForgotten::class]);

    $this->artisan('deja:forget', ['--all' => true])->expectsConfirmation('Forget every key?', 'no');

    Event::assertNotDispatched(KeysForgotten::class);
});
