<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\Completed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Stores\DatabaseStore;

/**
 * Build the database store under test.
 *
 * @return DatabaseStore The store.
 */
function raceStore(): DatabaseStore
{
    return new DatabaseStore(app(ConnectionResolverInterface::class), null, 'deja_keys');
}

/**
 * Run a callback once, right after the first query whose SQL starts with the given verb.
 *
 * @param string $verb The SQL verb to wait for, such as "insert" or "select".
 * @param Closure(): void $interleave The concurrent work to inject.
 * @return void
 */
function interleaveAfter(string $verb, Closure $interleave): void
{
    $armed = true;

    DB::listen(function (QueryExecuted $query) use (&$armed, $verb, $interleave): void {
        if ($armed && str_starts_with(strtolower($query->sql), $verb)) {
            $armed = false;
            $interleave();
        }
    });
}

it('sees a completion that lands between its failed insert and its read', function (): void {
    $key = new IdempotencyKey(new Scope('user', '1'), 'POST', 'api.test', '/orders', 'k');
    $first = raceStore()->claim($key, 'fp', 30);
    assert($first instanceof Claimed);

    interleaveAfter('insert', function () use ($key, $first): void {
        raceStore()->complete($key, $first->owner, new StoredResult(201, [], 'done'), 3600);
    });

    $second = raceStore()->claim($key, 'fp', 30);

    expect($second)->toBeInstanceOf(Completed::class)
        ->and($second->result->body)->toBe('done');
});

it('lets only one caller take over an expired lease when two race for it', function (): void {
    $key = new IdempotencyKey(new Scope('user', '1'), 'POST', 'api.test', '/orders', 'k');
    raceStore()->claim($key, 'fp', 10);
    $this->travel(11)->seconds();

    $rival = null;
    interleaveAfter('select', function () use ($key, &$rival): void {
        $rival = raceStore()->claim($key, 'fp', 10);
    });

    $mine = raceStore()->claim($key, 'fp', 10);

    expect($rival)->toBeInstanceOf(Claimed::class)
        ->and($mine)->toBeInstanceOf(InProgress::class);
});
