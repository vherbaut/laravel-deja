<?php

declare(strict_types=1);

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Enums\ReleaseReason;
use Vherbaut\Deja\Events\KeyReleased;
use Vherbaut\Deja\Http\Middleware\Idempotent;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    $this->runs = 0;

    Route::middleware('web')->get('/checkout', fn (): string => 'form')->name('checkout.create');
    Route::middleware('web')->post('/checkout', function (Request $request): RedirectResponse {
        $request->validate(['item' => ['required', 'string']]);
        $this->runs++;

        return to_route('checkout.create')->with('status', 'Order placed');
    })->middleware(Idempotent::using());
});

it('does not store a validation failure, so the fixed form runs with the same key', function (): void {
    $this->from('/checkout')->post('/checkout', ['_deja_key' => 'form-1', 'item' => ''])
        ->assertRedirect('/checkout')
        ->assertSessionHasErrors('item');

    $this->from('/checkout')->post('/checkout', ['_deja_key' => 'form-1', 'item' => 'book'])
        ->assertRedirect('/checkout')
        ->assertSessionHas('status', 'Order placed');

    expect($this->runs)->toBe(1);
});

it('validates an invalid form again, so its errors are shown every time', function (): void {
    $this->from('/checkout')->post('/checkout', ['_deja_key' => 'form-2', 'item' => ''])->assertSessionHasErrors('item');
    $this->flushSession();

    $this->from('/checkout')->post('/checkout', ['_deja_key' => 'form-2', 'item' => ''])
        ->assertRedirect('/checkout')
        ->assertSessionHasErrors('item');

    expect(DB::table('deja_keys')->count())->toBe(0);
});

it('releases the key with the validation reason', function (): void {
    Event::fake([KeyReleased::class]);

    $this->from('/checkout')->post('/checkout', ['_deja_key' => 'form-3', 'item' => '']);

    Event::assertDispatched(KeyReleased::class, fn (KeyReleased $event): bool => $event->reason === ReleaseReason::Validation);
});

it('still replays a valid submission sent twice', function (): void {
    $this->post('/checkout', ['_deja_key' => 'form-4', 'item' => 'book'])->assertRedirect('/checkout');
    $this->flushSession();

    $this->post('/checkout', ['_deja_key' => 'form-4', 'item' => 'book'])
        ->assertRedirect('/checkout')
        ->assertHeader('Idempotency-Replayed', 'true')
        ->assertSessionHas('status', 'Order placed');

    expect($this->runs)->toBe(1);
});
