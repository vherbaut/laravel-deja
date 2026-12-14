<?php

declare(strict_types=1);

use Illuminate\Foundation\Bus\PendingDispatch;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Jobs\Middleware\IdempotentJob;
use Vherbaut\Deja\Tests\Fixtures\Jobs\SyncOrder;

beforeEach(function (): void {
    config()->set('queue.default', 'sync');
    SyncOrder::$log = [];
    SyncOrder::$nextRun = null;
});

it('runs a job once per key', function (): void {
    dispatch(new SyncOrder(1));
    dispatch(new SyncOrder(1));
    dispatch(new SyncOrder(2));

    expect(SyncOrder::$log)->toBe(['ran 1', 'ran 2']);
});

it('releases the key when the job throws, so a retry runs', function (): void {
    SyncOrder::$nextRun = fn (): never => throw new RuntimeException('api down');

    expect(fn (): PendingDispatch => dispatch(new SyncOrder(1)))->toThrow(RuntimeException::class, 'api down');

    dispatch(new SyncOrder(1));

    expect(SyncOrder::$log)->toBe(['ran 1', 'ran 1']);
});

it('releases the key when the job releases itself', function (): void {
    SyncOrder::$nextRun = fn (SyncOrder $job) => $job->release(30);
    dispatch(new SyncOrder(1));
    dispatch(new SyncOrder(1));

    expect(SyncOrder::$log)->toBe(['ran 1', 'released 1 for 30s', 'ran 1']);
});

it('puts the job back on the queue while the same key runs elsewhere', function (): void {
    SyncOrder::$nextRun = fn (): PendingDispatch => dispatch(new SyncOrder(1));
    dispatch(new SyncOrder(1));

    expect(SyncOrder::$log[0])->toBe('ran 1')
        ->and(SyncOrder::$log[1])->toMatch('/^released 1 for \d+s$/')
        ->and(SyncOrder::$log)->toHaveCount(2);
});

it('holds the key for the job timeout plus a margin', function (): void {
    $this->freezeTime();
    SyncOrder::$nextRun = function (): void {
        $record = iterator_to_array(app(IdempotencyStore::class)->list(new KeyFilter(clientKey: 'sync-order:1')), false)[0];

        expect($record->lockedUntil - $record->createdAt)->toBe(150)
            ->and($record->scopeType)->toBe('job')
            ->and($record->path)->toBe(SyncOrder::class);
    };
    $job = new SyncOrder(1);
    $job->timeout = 120;

    dispatch($job);
});

it('keeps the key and options of the middleware', function (): void {
    $middleware = new IdempotentJob('k', ttl: 60, lease: 10);

    expect($middleware->key)->toBe('k')
        ->and($middleware->ttl)->toBe(60)
        ->and($middleware->lease)->toBe(10);
});

it('refuses a job that cannot be put back on the queue', function (): void {
    (new IdempotentJob('k'))->handle(new stdClass, fn (): null => null);
})->throws(LogicException::class, 'InteractsWithQueue');
