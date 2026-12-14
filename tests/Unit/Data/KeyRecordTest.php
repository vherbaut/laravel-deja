<?php

declare(strict_types=1);

use Vherbaut\Deja\Data\KeyFilter;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\KeyState;

/**
 * Build a record for the serialization tests.
 *
 * @param KeyState $state The state of the record.
 * @return KeyRecord The record.
 */
function sampleRecord(KeyState $state = KeyState::Completed): KeyRecord
{
    return new KeyRecord(
        hash: str_repeat('a', 64),
        scopeType: 'user',
        scopeId: '7',
        clientKey: 'client',
        method: 'POST',
        host: 'api.test',
        path: '/orders',
        fingerprint: 'fp',
        state: $state,
        status: 201,
        lockedUntil: null,
        expiresAt: 2000,
        createdAt: 1000,
    );
}

it('round trips a record through scalars', function (): void {
    expect(KeyRecord::fromArray(sampleRecord()->toArray()))->toEqual(sampleRecord());
});

it('rejects malformed record data', function (array $data): void {
    expect(KeyRecord::fromArray($data))->toBeNull();
})->with([
    'empty' => [[]],
    'unknown state' => [['state' => 'gone'] + sampleRecord()->toArray()],
    'string expiry' => [['expires_at' => '2000'] + sampleRecord()->toArray()],
]);

it('round trips a binary result through scalars', function (): void {
    $result = new StoredResult(200, ['X-Test' => ['1']], "\x00\xff binary", 'gzip', ['a=b; path=/'], ['status' => 'Saved']);

    expect(StoredResult::fromArray(json_decode((string) json_encode($result->toArray()), true)))->toEqual($result);
});

it('rejects a result whose body is not base64', function (): void {
    expect(StoredResult::fromArray(['status' => 200, 'headers' => [], 'body' => '%%%']))->toBeNull();
});

it('matches records against every criterion of a filter', function (): void {
    $record = sampleRecord();

    expect((new KeyFilter)->matches($record))->toBeTrue()
        ->and((new KeyFilter(scopeType: 'user', scopeId: '7', clientKey: 'client', state: KeyState::Completed))->matches($record))->toBeTrue()
        ->and((new KeyFilter(scopeId: '8'))->matches($record))->toBeFalse()
        ->and((new KeyFilter(state: KeyState::Processing))->matches($record))->toBeFalse();
});
