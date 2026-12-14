<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('sends a fresh uuid v7 in the configured header', function (): void {
    Http::fake();

    Http::idempotent()->post('https://psp.test/charges', ['amount' => 100]);

    Http::assertSent(fn (Request $request): bool => preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        $request->header('Idempotency-Key')[0] ?? '',
    ) === 1);
});

it('keeps the same key across retries', function (): void {
    Http::fake(['*' => Http::sequence()->push('down', 503)->push('down', 503)->push('ok', 201)]);
    $keys = [];

    $response = Http::idempotent()
        ->retry(3, 0, throw: false)
        ->withMiddleware(function (callable $handler) use (&$keys): Closure {
            return function ($request, array $options) use ($handler, &$keys) {
                $keys[] = $request->getHeaderLine('Idempotency-Key');

                return $handler($request, $options);
            };
        })
        ->post('https://psp.test/charges');

    expect($response->status())->toBe(201)
        ->and($keys)->toHaveCount(3)
        ->and(array_unique($keys))->toHaveCount(1);
});

it('uses a new key for each pending request', function (): void {
    Http::fake();

    Http::idempotent()->post('https://psp.test/charges');
    Http::idempotent()->post('https://psp.test/charges');

    $keys = Http::recorded()->map(fn (array $pair): string => $pair[0]->header('Idempotency-Key')[0]);

    expect($keys->unique())->toHaveCount(2);
});

it('sends a given key in a given header', function (): void {
    Http::fake();

    Http::idempotent('charge:42', 'X-Request-Id')->post('https://psp.test/charges');

    Http::assertSent(fn (Request $request): bool => $request->header('X-Request-Id') === ['charge:42']
        && ! $request->hasHeader('Idempotency-Key'));
});

it('follows the header configured for incoming requests', function (): void {
    config()->set('deja.header', 'X-Deja-Key');
    Http::fake();

    Http::idempotent('k')->post('https://psp.test/charges');

    Http::assertSent(fn (Request $request): bool => $request->header('X-Deja-Key') === ['k']);
});
