<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Events\KeyReleased;
use Vherbaut\Deja\Events\NotStorable;
use Vherbaut\Deja\Events\OwnershipLost;
use Vherbaut\Deja\Http\Middleware\Idempotent;
use Vherbaut\Deja\Tests\Fixtures\InterleavingStore;

it('never replays the response of another resource sharing the key (bug 1)', function (): void {
    $runs = 0;
    Route::patch('/orders/{id}', function (string $id) use (&$runs): JsonResponse {
        $runs++;

        return new JsonResponse(['order' => $id]);
    })->middleware(Idempotent::using());

    $first = $this->patchJson('/orders/1', ['status' => 'paid'], ['Idempotency-Key' => 'same-key']);
    $second = $this->patchJson('/orders/2', ['status' => 'paid'], ['Idempotency-Key' => 'same-key']);

    expect($runs)->toBe(2)
        ->and($first->json('order'))->toBe('1')
        ->and($second->json('order'))->toBe('2')
        ->and($second->headers->has('Idempotency-Replayed'))->toBeFalse();
});

it('executes once when another request completes right before the claim (bug 2)', function (): void {
    $runs = 0;
    Route::post('/payments', function () use (&$runs): JsonResponse {
        $runs++;

        return new JsonResponse(['paid' => true], 201);
    })->middleware(Idempotent::using());

    $store = InterleavingStore::wrap($this->app);
    $store->beforeNextClaim(function (IdempotencyStore $inner, IdempotencyKey $key, string $fingerprint) use (&$runs): void {
        $claim = $inner->claim($key, $fingerprint, 30);
        $runs++;
        $inner->complete($key, $claim->owner, new StoredResult(201, ['Content-Type' => ['application/json']], '{"paid":"by A"}'), 3600);
    });

    $response = $this->postJson('/payments', ['amount' => 10], ['Idempotency-Key' => 'pay-1']);

    expect($runs)->toBe(1)
        ->and($response->status())->toBe(201)
        ->and($response->json('paid'))->toBe('by A')
        ->and($response->headers->get('Idempotency-Replayed'))->toBe('true');
});

it('refuses to complete for an owner whose lease was taken over', function (): void {
    Event::fake([OwnershipLost::class]);

    Route::post('/slow', function (Request $request): JsonResponse {
        Date::setTestNow(Date::now()->addSeconds(61));
        $key = new IdempotencyKey(new Scope('ip', '127.0.0.1'), 'POST', 'localhost', '/slow', 'slow-1');
        app(IdempotencyStore::class)->claim($key, 'someone-else', 60);

        return new JsonResponse(['done' => true], 201);
    })->middleware(Idempotent::using());

    $response = $this->postJson('/slow', [], ['Idempotency-Key' => 'slow-1']);

    expect($response->status())->toBe(201);
    Event::assertDispatched(OwnershipLost::class);
    $this->assertDatabaseHas('deja_keys', ['client_key' => 'slow-1', 'fingerprint' => 'someone-else', 'state' => 'processing']);
});

it('runs normally after a validation error once the payload is fixed', function (): void {
    $runs = 0;
    Route::post('/orders', function (Request $request) use (&$runs): JsonResponse {
        $request->validate(['amount' => ['required', 'integer']]);
        $runs++;

        return new JsonResponse(['created' => true], 201);
    })->middleware(Idempotent::using());

    $this->postJson('/orders', ['amount' => 'ten'], ['Idempotency-Key' => 'order-1'])->assertStatus(422);
    $this->postJson('/orders', ['amount' => 10], ['Idempotency-Key' => 'order-1'])->assertStatus(201);

    expect($runs)->toBe(1);
});

it('does not store a 500 so the retry runs again', function (): void {
    $runs = 0;
    Route::post('/flaky', function () use (&$runs): JsonResponse {
        $runs++;

        return new JsonResponse(['ok' => $runs > 1], $runs > 1 ? 201 : 500);
    })->middleware(Idempotent::using());

    $this->postJson('/flaky', [], ['Idempotency-Key' => 'flaky-1'])->assertStatus(500);
    $this->postJson('/flaky', [], ['Idempotency-Key' => 'flaky-1'])->assertStatus(201);
    $this->postJson('/flaky', [], ['Idempotency-Key' => 'flaky-1'])->assertStatus(201)->assertHeader('Idempotency-Replayed', 'true');

    expect($runs)->toBe(2);
});

it('releases the key when the route throws', function (): void {
    $runs = 0;
    Route::post('/boom', function () use (&$runs): JsonResponse {
        $runs++;

        throw_if($runs === 1, RuntimeException::class, 'boom');

        return new JsonResponse(['ok' => true], 201);
    })->middleware(Idempotent::using());

    $this->postJson('/boom', [], ['Idempotency-Key' => 'boom-1'])->assertStatus(500);
    $this->postJson('/boom', [], ['Idempotency-Key' => 'boom-1'])->assertStatus(201);

    expect($runs)->toBe(2);
});

it('releases a streamed response and reports it as not storable', function (): void {
    Event::fake([NotStorable::class, KeyReleased::class]);
    $runs = 0;
    Route::post('/export', function () use (&$runs): StreamedResponse {
        $runs++;

        return new StreamedResponse(function (): void {
            echo 'csv';
        });
    })->middleware(Idempotent::using());

    $this->post('/export', [], ['Idempotency-Key' => 'export-1'])->assertOk();
    $this->post('/export', [], ['Idempotency-Key' => 'export-1'])->assertOk();

    expect($runs)->toBe(2);
    Event::assertDispatched(NotStorable::class);
    Event::assertDispatched(KeyReleased::class);
});
