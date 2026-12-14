<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Vherbaut\Deja\Support\Uuid7;

it('generates RFC 9562 version 7 uuids', function (): void {
    $uuid = Uuid7::generate();

    expect($uuid)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(Str::isUuid($uuid))->toBeTrue();
});

it('starts with the unix time in milliseconds, so keys sort by creation time', function (): void {
    Date::setTestNow(Date::createFromTimestampMs(1_765_000_000_123));

    $hex = str_replace('-', '', Uuid7::generate());

    expect(hexdec(substr($hex, 0, 12)))->toBe(1_765_000_000_123);
});

it('does not repeat itself', function (): void {
    $uuids = array_map(static fn (): string => Uuid7::generate(), range(1, 1000));

    expect(array_unique($uuids))->toHaveCount(1000);
});
