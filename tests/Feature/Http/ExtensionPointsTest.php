<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vherbaut\Deja\Exceptions\InvalidRouteOptions;
use Vherbaut\Deja\Exceptions\UnstorableResponse;
use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Http\Middleware\Idempotent;
use Vherbaut\Deja\Tests\Fixtures\Extensions\StoreEverything;
use Vherbaut\Deja\Tests\Fixtures\Extensions\TeamScope;

it('accepts the class name of a ScopeResolver as scope', function (): void {
    Route::post('/teams', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using(scope: TeamScope::class));

    $this->postJson('/teams', [], ['Idempotency-Key' => 'k', 'X-Team' => 'blue'])->assertStatus(201);

    $this->assertDatabaseHas('deja_keys', ['scope_type' => 'team', 'scope_id' => 'blue']);
});

it('rejects guests when the user scope has no fallback', function (): void {
    config()->set('deja.scopes.user.guest_fallback');
    Route::post('/private', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using());

    $this->withoutExceptionHandling()->postJson('/private', [], ['Idempotency-Key' => 'k']);
})->throws(AuthenticationException::class);

it('refuses a closure scope returning something unusable', function (): void {
    Deja::scope('broken', fn (Request $request): array => []);
    Route::post('/broken', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using(scope: 'broken'));

    $this->withoutExceptionHandling()->postJson('/broken', [], ['Idempotency-Key' => 'k']);
})->throws(UnexpectedValueException::class, 'must return a string, an int or a Scope');

it('uses a per route response policy class', function (): void {
    $runs = 0;
    Route::post('/fragile', function () use (&$runs): Response {
        $runs++;

        return new Response('down', 503);
    })->middleware(Idempotent::using(responsePolicy: StoreEverything::class));

    $this->postJson('/fragile', [], ['Idempotency-Key' => 'k']);
    $this->postJson('/fragile', [], ['Idempotency-Key' => 'k'])->assertStatus(503)->assertHeader('Idempotency-Replayed', 'true');

    expect($runs)->toBe(1);
});

it('refuses a per route class that does not implement the contract', function (): void {
    Route::post('/wrong', fn (): Response => new Response('ok'))->middleware(Idempotent::using(responsePolicy: TeamScope::class));

    $this->withoutExceptionHandling()->postJson('/wrong', [], ['Idempotency-Key' => 'k']);
})->throws(InvalidRouteOptions::class, 'responsePolicy must implement');

it('throws after releasing an unstorable response in reject mode', function (): void {
    config()->set('deja.unstorable', 'reject');
    Route::post('/stream', fn (): StreamedResponse => new StreamedResponse(fn (): int => print 'x'))->middleware(Idempotent::using());

    try {
        $this->withoutExceptionHandling()->post('/stream', [], ['Idempotency-Key' => 'k']);
    } finally {
        $this->assertDatabaseCount('deja_keys', 0);
    }
})->throws(UnstorableResponse::class);

it('reports the configured header in the missing key problem', function (): void {
    config()->set('deja.header', 'X-Request-Key');
    Route::post('/header', fn (): Response => new Response('ok'))->middleware(Idempotent::using());

    $this->postJson('/header')->assertStatus(400)->assertJsonPath('detail', 'This request must carry an idempotency key in the X-Request-Key header.');
    $this->postJson('/header', [], ['X-Request-Key' => 'k'])->assertOk();
});
