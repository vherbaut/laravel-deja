<?php

declare(strict_types=1);

use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Exceptions\InvalidRouteOptions;
use Vherbaut\Deja\Fingerprinting\Except;
use Vherbaut\Deja\Fingerprinting\Only;

it('round-trips through a middleware parameter', function (): void {
    $options = new RouteOptions(
        required: false,
        ttl: 3600,
        lease: 20,
        scope: 'team',
        format: 'uuid',
        store: [500],
        dontStore: ['4xx'],
        keyResolver: 'App\\Keys\\Resolver',
        fingerprinter: 'App\\Fingerprints\\Custom',
        responsePolicy: 'App\\Policies\\Custom',
        fingerprint: new Except(['client_ts', 'meta.trace']),
        withHeaders: ['X-Account'],
    );

    $encoded = $options->encode();

    expect($encoded)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and(RouteOptions::decode($encoded))->toEqual($options);
});

it('decodes nothing into the defaults', function (): void {
    expect(RouteOptions::decode(null))->toEqual(new RouteOptions)
        ->and(RouteOptions::decode(''))->toEqual(new RouteOptions);
});

it('refuses a tampered parameter', function (): void {
    RouteOptions::decode('not json at all');
})->throws(InvalidRouteOptions::class);

it('refuses an unknown key format', function (): void {
    new RouteOptions(format: 'ulid');
})->throws(InvalidRouteOptions::class);

it('refuses non positive durations', function (): void {
    new RouteOptions(ttl: 0);
})->throws(InvalidRouteOptions::class);

it('round-trips an Only filter', function (): void {
    $options = new RouteOptions(fingerprint: new Only(['amount']));

    expect(RouteOptions::decode($options->encode()))->toEqual($options);
});

it('refuses a malformed fingerprint filter', function (string $json): void {
    RouteOptions::decode(rtrim(strtr(base64_encode($json), '+/', '-_'), '='));
})->with([
    'unknown kind' => ['{"fingerprint":{"some":["a"]}}'],
    'two kinds' => ['{"fingerprint":{"only":["a"],"except":["b"]}}'],
    'non string field' => ['{"fingerprint":{"only":[1]}}'],
])->throws(InvalidRouteOptions::class, 'fingerprint');

it('refuses empty or invalid field names', function (): void {
    new Only(['amount', '']);
})->throws(InvalidArgumentException::class);

it('refuses invalid header names', function (): void {
    new RouteOptions(withHeaders: ['X Account']);
})->throws(InvalidRouteOptions::class, 'header');

it('keeps the header and field a route reads its key from', function (): void {
    $options = new RouteOptions(keyHeader: 'X-GitHub-Delivery', keyInput: 'data.id');

    expect(RouteOptions::decode($options->encode()))->toEqual($options);
});

it('refuses an invalid key header or an empty key field', function (array $arguments): void {
    new RouteOptions(...$arguments);
})->with([
    'header' => [['keyHeader' => 'X Delivery']],
    'field' => [['keyInput' => '']],
])->throws(InvalidRouteOptions::class);
