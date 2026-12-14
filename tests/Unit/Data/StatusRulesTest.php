<?php

declare(strict_types=1);

use Vherbaut\Deja\Data\StatusRules;

it('stores 2xx, 3xx and 4xx by default except 408, 409, 422 and 429', function (int $status, bool $expected): void {
    $rules = new StatusRules(globalStore: [], globalDontStore: [408, 409, 422, 429]);

    expect($rules->allows($status))->toBe($expected);
})->with([
    [100, false], [200, true], [201, true], [204, true], [302, true], [400, true], [404, true],
    [408, false], [409, false], [422, false], [429, false], [500, false], [503, false],
]);

it('lets route rules override global rules', function (): void {
    $rules = new StatusRules(
        globalStore: [],
        globalDontStore: [422],
        routeStore: [422, 500],
        routeDontStore: [404],
    );

    expect($rules->allows(422))->toBeTrue()
        ->and($rules->allows(500))->toBeTrue()
        ->and($rules->allows(404))->toBeFalse();
});

it('accepts ranges written as 5xx', function (): void {
    $rules = new StatusRules(globalStore: ['5xx'], globalDontStore: ['4xx']);

    expect($rules->allows(503))->toBeTrue()
        ->and($rules->allows(404))->toBeFalse()
        ->and($rules->allows(201))->toBeTrue();
});

it('rejects malformed rules', function (): void {
    new StatusRules(globalStore: ['oops'], globalDontStore: []);
})->throws(InvalidArgumentException::class);
