<?php

declare(strict_types=1);

use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Once\OnceInProgress;
use Vherbaut\Deja\Once\UnreplayableValue;

beforeEach(function (): void {
    $this->runs = 0;
});

it('runs the callback once and replays its value', function (): void {
    $send = function (): array {
        $this->runs++;

        return ['invoice' => 42, 'total' => 10.0, 'lines' => ['a', 'b'], 'note' => null];
    };

    $first = Deja::once('invoice:42:send', $send);
    $second = Deja::once('invoice:42:send', $send);

    expect($this->runs)->toBe(1)
        ->and($second)->toBe($first)
        ->and($second['total'])->toBeFloat();
});

it('runs separate keys separately', function (): void {
    Deja::once('a', fn () => $this->runs++);
    Deja::once('b', fn () => $this->runs++);

    expect($this->runs)->toBe(2);
});

it('releases the key when the callback throws, so the next call runs', function (): void {
    expect(fn () => Deja::once('flaky', fn (): never => throw new RuntimeException('down')))->toThrow(RuntimeException::class, 'down')
        ->and(Deja::once('flaky', fn (): string => 'up'))->toBe('up');
});

it('throws while the same key runs elsewhere', function (): void {
    Deja::once('report', function (): void {
        try {
            Deja::once('report', fn () => $this->runs++, lease: 45);
        } catch (OnceInProgress $onceInProgress) {
            expect($onceInProgress->key)->toBe('report')
                ->and($onceInProgress->retryAfter)->toBeBetween(1, 60);

            throw $onceInProgress;
        }
    });
})->throws(OnceInProgress::class, 'already running');

it('runs again once the ttl has elapsed', function (): void {
    Deja::once('daily', fn () => $this->runs++, ttl: 60);
    $this->travel(61)->seconds();
    Deja::once('daily', fn () => $this->runs++, ttl: 60);

    expect($this->runs)->toBe(2);
});

it('refuses values that cannot be replayed, without running the callback again', function (): void {
    $create = function (): ArrayObject {
        $this->runs++;

        return new ArrayObject;
    };

    expect(fn () => Deja::once('model', $create))->toThrow(UnreplayableValue::class, 'ArrayObject')
        ->and(fn () => Deja::once('model', $create))->toThrow(UnreplayableValue::class, 'ArrayObject')
        ->and($this->runs)->toBe(1);
});

it('refuses keys that are empty or too long', function (string $key): void {
    Deja::once($key, fn (): bool => true);
})->with(['empty' => [''], 'too long' => [str_repeat('k', 256)]])->throws(InvalidArgumentException::class);
