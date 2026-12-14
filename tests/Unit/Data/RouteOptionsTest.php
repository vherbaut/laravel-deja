<?php

declare(strict_types=1);

use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Exceptions\InvalidRouteOptions;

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
