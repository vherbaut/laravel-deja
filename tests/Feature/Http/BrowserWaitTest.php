<?php

declare(strict_types=1);

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Vherbaut\Deja\Events\KeyInProgress;
use Vherbaut\Deja\Http\Middleware\Idempotent;

const BROWSER = ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'];

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('deja.browser_wait', 5);
    $this->runs = 0;

    Route::middleware('web')->get('/orders/thanks', fn (): string => 'thanks')->name('orders.thanks');
    Route::middleware('web')->post('/orders', function (): RedirectResponse {
        $this->runs++;

        return to_route('orders.thanks')->with('status', 'Order placed');
    })->middleware(Idempotent::using());

    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER)->assertRedirect('/orders/thanks');
    $this->flushSession();

    $this->stored = (array) DB::table('deja_keys')->first();
    DB::table('deja_keys')->update([
        'state' => 'processing',
        'owner' => 'first-click',
        'locked_until' => now()->addSeconds(30)->getTimestamp(),
        'expires_at' => now()->addSeconds(30)->getTimestamp(),
    ]);
    Sleep::fake();
});

/**
 * Finish the first click after the given number of polls.
 *
 * @param int $polls The poll after which the first request completes.
 * @param array<string, mixed>|null $row The row to write back, or null to release the key.
 * @return void
 */
function finishFirstClickAfter(int $polls, ?array $row): void
{
    $count = 0;

    Sleep::whenFakingSleep(function () use (&$count, $polls, $row): void {
        if (++$count !== $polls) {
            return;
        }

        $row === null ? DB::table('deja_keys')->delete() : DB::table('deja_keys')->update($row);
    });
}

it('waits for the first click of a browser, then replays its redirect', function (): void {
    finishFirstClickAfter(3, $this->stored);

    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER)
        ->assertRedirect('/orders/thanks')
        ->assertHeader('Idempotency-Replayed', 'true')
        ->assertSessionHas('status', 'Order placed');

    Sleep::assertSleptTimes(3);
    expect($this->runs)->toBe(1);
});

it('runs the second click when the first one released the key while it waited', function (): void {
    finishFirstClickAfter(2, null);

    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER)->assertRedirect('/orders/thanks');

    expect($this->runs)->toBe(2);
});

it('answers 409 once the browser waited browser_wait seconds', function (): void {
    config()->set('deja.browser_wait', 2);

    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER)->assertStatus(409);

    Sleep::assertSequence([
        Sleep::usleep(100_000),
        Sleep::usleep(200_000),
        Sleep::usleep(400_000),
        Sleep::usleep(800_000),
        Sleep::usleep(500_000),
    ]);
});

it('spaces out its polls up to one second, so a long wait reads the store a few times only', function (): void {
    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER)->assertStatus(409);

    Sleep::assertSleptTimes(8);
});

it('dispatches KeyInProgress once per waiting request', function (): void {
    Event::fake([KeyInProgress::class]);
    finishFirstClickAfter(4, $this->stored);

    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER);

    Event::assertDispatchedTimes(KeyInProgress::class, 1);
});

it('answers 409 at once to API clients', function (array $headers): void {
    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], $headers)->assertStatus(409)->assertHeader('Retry-After');

    Sleep::assertNeverSlept();
})->with([
    'json' => [['Accept' => 'application/json']],
    'any type' => [['Accept' => '*/*']],
]);

it('answers 409 at once by default', function (): void {
    config()->set('deja.browser_wait', (require __DIR__.'/../../../config/deja.php')['browser_wait']);

    $this->post('/orders', ['_deja_key' => 'click', 'item' => 'book'], BROWSER)->assertStatus(409);

    Sleep::assertNeverSlept();
});
