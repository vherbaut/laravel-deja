<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Events\FingerprintMismatch;
use Vherbaut\Deja\Events\KeyClaimed;
use Vherbaut\Deja\Events\KeyInProgress;
use Vherbaut\Deja\Events\ResponseReplayed;
use Vherbaut\Deja\Events\ResponseStored;
use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Fingerprinting\Except;
use Vherbaut\Deja\Http\Middleware\Idempotent;

beforeEach(function (): void {
    $this->runs = 0;
    Route::post('/orders', function (): JsonResponse {
        $this->runs++;

        return (new JsonResponse(['run' => $this->runs], 201))
            ->header('X-Trace', 'abc')
            ->withCookie(cookie('flash', 'value'));
    })->middleware(Idempotent::using());
});

/**
 * Turn the stored key back into a processing claim held by another request.
 *
 * @return void
 */
function markInProgress(): void
{
    DB::table('deja_keys')->update([
        'state' => 'processing',
        'owner' => 'another-request',
        'locked_until' => now()->addSeconds(30)->getTimestamp(),
        'expires_at' => now()->addSeconds(30)->getTimestamp(),
    ]);
}

it('replays the stored response with the replay header', function (): void {
    Event::fake([KeyClaimed::class, ResponseStored::class, ResponseReplayed::class]);

    $first = $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);
    $second = $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);

    expect($this->runs)->toBe(1)
        ->and($second->status())->toBe(201)
        ->and($second->getContent())->toBe($first->getContent())
        ->and($second->headers->get('X-Trace'))->toBe('abc')
        ->and($second->headers->get('Idempotency-Replayed'))->toBe('true')
        ->and($first->headers->has('Idempotency-Replayed'))->toBeFalse()
        ->and($second->headers->getCookies())->toBe([]);

    Event::assertDispatchedTimes(KeyClaimed::class, 1);
    Event::assertDispatchedTimes(ResponseStored::class, 1);
    Event::assertDispatchedTimes(ResponseReplayed::class, 1);
});

it('treats the payload with its keys in any order as the same request', function (): void {
    $this->postJson('/orders', ['a' => 1, 'b' => ['y' => 2, 'x' => 1]], ['Idempotency-Key' => 'k1']);
    $this->postJson('/orders', ['b' => ['x' => 1, 'y' => 2], 'a' => 1], ['Idempotency-Key' => 'k1'])
        ->assertHeader('Idempotency-Replayed', 'true');

    expect($this->runs)->toBe(1);
});

it('answers 422 when a completed key comes back with another payload', function (): void {
    Event::fake([FingerprintMismatch::class]);

    $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);
    $this->postJson('/orders', ['a' => 2], ['Idempotency-Key' => 'k1'])
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 422);

    expect($this->runs)->toBe(1);
    Event::assertDispatched(FingerprintMismatch::class);
});

it('answers 409 with Retry-After while the same request is in progress', function (): void {
    Event::fake([KeyInProgress::class]);
    $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);
    markInProgress();

    $response = $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);

    $response->assertStatus(409)->assertJsonPath('status', 409);
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThanOrEqual(29);
    Event::assertDispatched(KeyInProgress::class);
});

it('answers 422 and not 409 when another payload arrives while in progress', function (): void {
    $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);
    markInProgress();

    $this->postJson('/orders', ['a' => 2], ['Idempotency-Key' => 'k1'])->assertStatus(422);
});

it('answers 400 when the key is missing', function (): void {
    $this->postJson('/orders', ['a' => 1])
        ->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['type', 'title', 'status', 'detail']);

    expect($this->runs)->toBe(0);
});

it('runs without protection when the key is optional and missing', function (): void {
    Route::post('/optional', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using(required: false));

    $this->postJson('/optional')->assertStatus(201);
    $this->postJson('/optional')->assertStatus(201)->assertHeaderMissing('Idempotency-Replayed');
});

it('answers 400 for an invalid key', function (string $key): void {
    $this->postJson('/orders', [], ['Idempotency-Key' => $key])->assertStatus(400);

    expect($this->runs)->toBe(0);
})->with([
    'too long' => str_repeat('a', 256),
    'control character' => "abc\tdef",
]);

it('enforces the uuid format when asked', function (): void {
    Route::post('/uuid', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using(format: 'uuid'));

    $this->postJson('/uuid', [], ['Idempotency-Key' => 'not-a-uuid'])->assertStatus(400);
    $this->postJson('/uuid', [], ['Idempotency-Key' => '0193b6c2-6f4a-7c3e-9b1d-2f1e8a4c5d6e'])->assertStatus(201);
});

it('reads the key from the form field filled by @deja', function (): void {
    $this->post('/orders', ['a' => '1', '_deja_key' => 'form-1']);
    $this->post('/orders', ['a' => '1', '_deja_key' => 'form-1'])->assertHeader('Idempotency-Replayed', 'true');

    expect($this->runs)->toBe(1);
});

it('ignores the csrf token in the fingerprint', function (): void {
    $this->post('/orders', ['a' => '1', '_token' => 'one', '_deja_key' => 'form-1']);
    $this->post('/orders', ['a' => '1', '_token' => 'two', '_deja_key' => 'form-1'])->assertHeader('Idempotency-Replayed', 'true');
});

it('lets GET requests through untouched', function (): void {
    Route::get('/orders', fn (): Response => new Response('list'))->middleware(Idempotent::using());

    $this->get('/orders')->assertOk();
});

it('separates users from each other', function (): void {
    $this->actingAs((new User)->forceFill(['id' => 1]))->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);
    $this->actingAs((new User)->forceFill(['id' => 2]))->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1'])
        ->assertHeaderMissing('Idempotency-Replayed');

    expect($this->runs)->toBe(2);
    $this->assertDatabaseHas('deja_keys', ['scope_type' => 'user', 'scope_id' => '2']);
});

it('records the ip fallback of guests as the scope', function (): void {
    $this->postJson('/orders', ['a' => 1], ['Idempotency-Key' => 'k1']);

    $this->assertDatabaseHas('deja_keys', ['scope_type' => 'ip', 'scope_id' => '127.0.0.1']);
});

it('lets the application replace the error renderer', function (): void {
    Deja::renderErrorsUsing(fn ($problem): Response => new Response("custom {$problem->type->value}", $problem->status));

    $this->postJson('/orders')->assertStatus(400)->assertSee('custom missing-key');
});

it('uses the alias without options', function (): void {
    Route::post('/alias', fn (): Response => new Response('ok', 201))->middleware('deja');

    $this->postJson('/alias', [], ['Idempotency-Key' => 'a1']);
    $this->postJson('/alias', [], ['Idempotency-Key' => 'a1'])->assertHeader('Idempotency-Replayed', 'true');
});

it('stores a status that a route explicitly allows', function (): void {
    Route::post('/conflict', fn (): Response => new Response('taken', 409))->middleware(Idempotent::using(store: [409]));

    $this->postJson('/conflict', [], ['Idempotency-Key' => 'c1']);
    $this->postJson('/conflict', [], ['Idempotency-Key' => 'c1'])->assertStatus(409)->assertHeader('Idempotency-Replayed', 'true');
});

it('replays a request whose excluded fields changed', function (): void {
    Route::post('/payments', function (): JsonResponse {
        $this->runs++;

        return new JsonResponse(['run' => $this->runs], 201);
    })->middleware(Idempotent::using(fingerprint: new Except(['client_ts']), withHeaders: ['X-Account']));

    $headers = ['Idempotency-Key' => 'k1', 'X-Account' => 'acme'];
    $this->postJson('/payments', ['amount' => 10, 'client_ts' => 1], $headers)->assertCreated();
    $replayed = $this->postJson('/payments', ['amount' => 10, 'client_ts' => 2], $headers);
    $otherAccount = $this->postJson('/payments', ['amount' => 10, 'client_ts' => 3], ['X-Account' => 'globex'] + $headers);

    expect($this->runs)->toBe(1)
        ->and($replayed->headers->get('Idempotency-Replayed'))->toBe('true')
        ->and($otherAccount->status())->toBe(422);
});

it('translates its errors', function (): void {
    app()->setLocale('fr');
    Route::post('/uuid', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using(format: 'uuid'));

    $this->postJson('/orders')->assertJson([
        'title' => "Clé d'idempotence requise",
        'detail' => "Cette requête doit porter une clé d'idempotence dans l'en-tête Idempotency-Key.",
    ]);
    $this->postJson('/uuid', [], ['Idempotency-Key' => 'nope'])->assertJson([
        'detail' => "La clé d'idempotence doit comporter de 1 à 255 caractères ASCII imprimables et être un UUID.",
    ]);
});

it('explains the uuid rule in English', function (): void {
    Route::post('/uuid', fn (): Response => new Response('ok', 201))->middleware(Idempotent::using(format: 'uuid'));

    $this->postJson('/uuid', [], ['Idempotency-Key' => 'nope'])->assertJson([
        'detail' => 'The idempotency key must be 1 to 255 printable ASCII characters and a UUID.',
    ]);
});
