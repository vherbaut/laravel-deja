<?php

declare(strict_types=1);

use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;

it('hashes every component with sha256', function (): void {
    $key = new IdempotencyKey(new Scope('user', '42'), 'PATCH', 'api.test', '/orders/1', 'abc');

    expect($key->hash)->toHaveLength(64)->toMatch('/^[0-9a-f]{64}$/');
});

it('changes the hash when the real path changes', function (): void {
    $first = new IdempotencyKey(new Scope('user', '42'), 'PATCH', 'api.test', '/orders/1', 'abc');
    $second = new IdempotencyKey(new Scope('user', '42'), 'PATCH', 'api.test', '/orders/2', 'abc');

    expect($first->hash)->not->toBe($second->hash);
});

it('changes the hash when the host, method or scope changes', function (IdempotencyKey $other): void {
    $base = new IdempotencyKey(new Scope('user', '42'), 'POST', 'api.test', '/orders', 'abc');

    expect($base->hash)->not->toBe($other->hash);
})->with([
    'host' => fn (): IdempotencyKey => new IdempotencyKey(new Scope('user', '42'), 'POST', 'other.test', '/orders', 'abc'),
    'method' => fn (): IdempotencyKey => new IdempotencyKey(new Scope('user', '42'), 'PUT', 'api.test', '/orders', 'abc'),
    'scope id' => fn (): IdempotencyKey => new IdempotencyKey(new Scope('user', '43'), 'POST', 'api.test', '/orders', 'abc'),
    'scope type' => fn (): IdempotencyKey => new IdempotencyKey(new Scope('ip', '42'), 'POST', 'api.test', '/orders', 'abc'),
]);

it('cannot be confused by moving separators between components', function (): void {
    $first = new IdempotencyKey(new Scope('user', 'a|b'), 'POST', 'h', '/p', 'k');
    $second = new IdempotencyKey(new Scope('user', 'a'), 'POST', 'h', '/p', 'b|k');

    expect($first->hash)->not->toBe($second->hash);
});

it('distinguishes a null scope id from an empty one', function (): void {
    $global = new IdempotencyKey(new Scope('global', null), 'POST', 'h', '/p', 'k');
    $empty = new IdempotencyKey(new Scope('global', ''), 'POST', 'h', '/p', 'k');

    expect($global->hash)->not->toBe($empty->hash);
});
