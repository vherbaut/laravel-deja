<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Exceptions\InvalidRouteOptions;
use Vherbaut\Deja\Http\Middleware\Idempotent;

beforeEach(function (): void {
    $this->runs = 0;
    $handle = function (): JsonResponse {
        $this->runs++;

        return new JsonResponse(['received' => $this->runs]);
    };

    Route::post('/webhooks/github', $handle)->middleware(Idempotent::webhook(header: 'X-GitHub-Delivery'));
    Route::post('/webhooks/stripe', $handle)->middleware(Idempotent::webhook(input: 'id'));
});

it('handles a delivery once, whoever sends it again', function (): void {
    $this->postJson('/webhooks/github', ['action' => 'opened'], ['X-GitHub-Delivery' => 'd-1'])->assertOk();
    $replay = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
        ->postJson('/webhooks/github', ['action' => 'opened'], ['X-GitHub-Delivery' => 'd-1']);

    expect($this->runs)->toBe(1)
        ->and($replay->headers->get('Idempotency-Replayed'))->toBe('true');
});

it('reads the key from a body field', function (): void {
    $event = ['id' => 'evt_1', 'type' => 'charge.succeeded'];

    $this->postJson('/webhooks/stripe', $event)->assertOk();
    $this->postJson('/webhooks/stripe', $event)->assertOk();
    $this->postJson('/webhooks/stripe', ['id' => 'evt_2', 'type' => 'charge.succeeded'])->assertOk();

    expect($this->runs)->toBe(2);
});

it('answers 422 when the same event id comes back with another body', function (): void {
    $this->postJson('/webhooks/stripe', ['id' => 'evt_1', 'type' => 'charge.succeeded'])->assertOk();

    $this->postJson('/webhooks/stripe', ['id' => 'evt_1', 'type' => 'charge.refunded'])->assertStatus(422);
    expect($this->runs)->toBe(1);
});

it('rejects a delivery without its id, naming where it is expected', function (): void {
    $this->postJson('/webhooks/github', [], ['Idempotency-Key' => 'k'])
        ->assertStatus(400)
        ->assertJsonPath('detail', 'This request must carry an idempotency key in the X-GitHub-Delivery header.');

    $this->postJson('/webhooks/stripe', ['_deja_key' => 'k'])
        ->assertStatus(400)
        ->assertJsonPath('detail', 'This request must carry an idempotency key in the id field.');

    expect($this->runs)->toBe(0);
});

it('names the field in French too', function (): void {
    app()->setLocale('fr');

    $this->postJson('/webhooks/stripe', [])->assertJsonPath('detail', "Cette requête doit porter une clé d'idempotence dans le champ id.");
});

it('needs a header or a field to read the event id from', function (): void {
    Idempotent::webhook();
})->throws(InvalidRouteOptions::class, 'webhook needs a header or an input field');

it('lets any route read its key from its own header or field', function (): void {
    Route::post('/imports', fn (): JsonResponse => new JsonResponse(['run' => ++$this->runs]))
        ->middleware(Idempotent::using(keyHeader: 'X-Import-Id'));

    $this->postJson('/imports', [], ['X-Import-Id' => 'i-1']);
    $this->postJson('/imports', [], ['X-Import-Id' => 'i-1']);

    expect($this->runs)->toBe(1);
});
