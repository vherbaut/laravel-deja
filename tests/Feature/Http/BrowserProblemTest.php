<?php

declare(strict_types=1);

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Http\Middleware\Idempotent;

const BROWSER_NAVIGATION = ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'];

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('app.debug', false);

    Route::middleware('web')->post('/orders', fn (): RedirectResponse => back())
        ->middleware(Idempotent::using(required: true));
});

/**
 * Put the key "click" of a browser order in progress.
 *
 * @return void
 */
function orderInProgress(): void
{
    test()->post('/orders', ['_deja_key' => 'click'], BROWSER_NAVIGATION);
    test()->flushSession();
    DB::table('deja_keys')->update(['state' => 'processing', 'owner' => 'first', 'locked_until' => now()->addSeconds(30)->getTimestamp()]);
}

it('shows browsers an HTML error page instead of a problem document', function (): void {
    $response = $this->post('/orders', [], BROWSER_NAVIGATION)->assertStatus(400);

    expect($response->headers->get('Content-Type'))->toStartWith('text/html');
});

it('renders the error view of the app, with the translated detail and the Retry-After header', function (): void {
    config()->set('view.paths', [__DIR__.'/../../Fixtures/views']);
    orderInProgress();

    $this->post('/orders', ['_deja_key' => 'click'], BROWSER_NAVIGATION)
        ->assertStatus(409)
        ->assertHeader('Retry-After')
        ->assertSee('Still working')
        ->assertSee('A request with this idempotency key is still being processed.');
});

it('keeps the problem document for API clients', function (array $headers): void {
    orderInProgress();

    $this->post('/orders', ['_deja_key' => 'click'], $headers)
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json');
})->with([
    'json' => [['Accept' => 'application/json']],
    'any type' => [['Accept' => '*/*']],
    'axios' => [['Accept' => 'application/json, text/plain, */*', 'X-Requested-With' => 'XMLHttpRequest']],
]);

it('tells the developer of a form without a key to add @deja', function (): void {
    config()->set('view.paths', [__DIR__.'/../../Fixtures/views']);

    $this->post('/orders', [], BROWSER_NAVIGATION)
        ->assertStatus(400)
        ->assertSee('add the @deja directive inside it');
});

it('names the header to API clients without a key', function (): void {
    $this->post('/orders', [], ['Accept' => 'application/json'])
        ->assertStatus(400)
        ->assertJsonPath('detail', 'This request must carry an idempotency key in the Idempotency-Key header.');
});
