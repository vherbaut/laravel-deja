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

it('stores a redirect with errors written by hand, so a side effect never runs twice', function (): void {
    Route::middleware('web')->post('/charge', function (): RedirectResponse {
        $this->runs++;

        return back()->withErrors(['coupon' => 'Coupon expired, but your card was charged.']);
    })->middleware(Idempotent::using());

    $this->from('/checkout')->post('/charge', ['_deja_key' => 'charge-1'])->assertSessionHasErrors('coupon');
    $this->flushSession();

    $this->from('/checkout')->post('/charge', ['_deja_key' => 'charge-1'])
        ->assertHeader('Idempotency-Replayed', 'true')
        ->assertSessionHasErrors('coupon');

    expect($this->runs)->toBe(1);
});

it('releases a JSON validation failure with the validation reason', function (): void {
    Event::fake([KeyReleased::class]);

    $this->postJson('/checkout', ['item' => ''], ['Idempotency-Key' => 'json-1'])->assertUnprocessable();

    Event::assertDispatched(KeyReleased::class, fn (KeyReleased $event): bool => $event->reason === ReleaseReason::Validation);
});

it('replays the errors of every named error bag', function (): void {
    Route::middleware('web')->post('/login', function (): RedirectResponse {
        $this->runs++;

        return back()->withErrors(['email' => ['Unknown email.', 'Try again.']], 'login');
    })->middleware(Idempotent::using());

    $this->from('/login')->post('/login', ['_deja_key' => 'login-1']);
    $this->flushSession();

    $this->from('/login')->post('/login', ['_deja_key' => 'login-1'])->assertHeader('Idempotency-Replayed', 'true');

    expect(session('errors')->getBag('login')->get('email'))->toBe(['Unknown email.', 'Try again.'])
        ->and($this->runs)->toBe(1);
});
