<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use Vherbaut\Deja\Contracts\Fingerprinter;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Http\Middleware\Idempotent;
use Vherbaut\Deja\Stores\InMemoryStore;
use Vherbaut\Deja\Testing\DejaFake;

beforeEach(function (): void {
    Route::post('/orders', fn (): JsonResponse => new JsonResponse(['ok' => true], 201))->middleware(Idempotent::using());
    Route::post('/invalid', fn (): JsonResponse => new JsonResponse(['errors' => []], 422))->middleware(Idempotent::using());
});

it('keeps keys in memory instead of the configured store', function (): void {
    $fake = Deja::fake();

    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1'])->assertCreated();

    expect($fake)->toBeInstanceOf(DejaFake::class)
        ->and(Deja::store())->toBeInstanceOf(InMemoryStore::class)
        ->and(DB::table('deja_keys')->count())->toBe(0);
});

it('asserts replays by path', function (): void {
    Deja::fake();

    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1']);
    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1']);
    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1']);

    Deja::assertReplayed('/orders');
    Deja::assertReplayed('orders', times: 2);
    Deja::assertStored('/orders', times: 1);
});

it('fails when the expected replay did not happen', function (): void {
    Deja::fake();

    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1']);

    Deja::assertReplayed('/orders');
})->throws(AssertionFailedError::class, 'Expected [/orders] to be replayed');

it('fails when the replay count differs', function (): void {
    Deja::fake();

    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1']);
    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1']);

    Deja::assertReplayed('/orders', times: 2);
})->throws(AssertionFailedError::class, 'replayed 2 times, but it was replayed 1 time');

it('asserts responses that were not stored', function (): void {
    Deja::fake();

    $this->postJson('/invalid', [], ['Idempotency-Key' => 'k1'])->assertStatus(422);

    Deja::assertNotStored('/invalid');
    expect(fn () => Deja::assertStored('/invalid'))->toThrow(AssertionFailedError::class);
});

it('asserts conflicts on keys still in progress', function (): void {
    Deja::fake();
    $key = new IdempotencyKey(new Scope('ip', '127.0.0.1'), 'POST', 'localhost', '/orders', 'k1');
    Deja::store()->claim($key, app(Fingerprinter::class)->fingerprint(
        Request::create('http://localhost/orders', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '[]'),
        new RouteOptions,
    ), 30);

    $this->postJson('/orders', [], ['Idempotency-Key' => 'k1'])->assertStatus(409);

    Deja::assertConflict('/orders');
    expect(fn () => Deja::assertConflict('/invalid'))->toThrow(AssertionFailedError::class);
});

it('still forwards the manager methods while faked', function (): void {
    Deja::fake();
    Deja::scope('team', fn (Request $request): string => 'blue');

    expect((string) Deja::field())->toContain('_deja_key');
});

it('counts a key reused with another payload as a conflict', function (): void {
    Deja::fake();

    $this->postJson('/orders', ['amount' => 1], ['Idempotency-Key' => 'k1'])->assertCreated();
    $this->postJson('/orders', ['amount' => 2], ['Idempotency-Key' => 'k1'])->assertStatus(422);

    Deja::assertConflict('/orders', times: 1);
});
