<?php

declare(strict_types=1);

use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Tests\Fixtures\Http\AttributedController;
use Vherbaut\Deja\Tests\Fixtures\Http\IdempotentController;

beforeEach(function (): void {
    AttributedController::$runs = 0;
    Route::post('/invoices', [AttributedController::class, 'store']);
    Route::post('/invoices/preview', [AttributedController::class, 'preview']);
    Route::post('/invoices/pay', [AttributedController::class, 'pay']);
});

it('protects a controller action through the native Laravel 13 attribute', function (): void {
    $this->postJson('/invoices', [], ['Idempotency-Key' => 'i1'])->assertStatus(201);
    $this->postJson('/invoices', [], ['Idempotency-Key' => 'i1'])->assertHeader('Idempotency-Replayed', 'true');
    $this->postJson('/invoices')->assertStatus(400);

    expect(AttributedController::$runs)->toBe(1);
})->skip(! class_exists(Middleware::class), 'Controller middleware attributes need Laravel 13.');

it('leaves other actions alone', function (): void {
    $this->postJson('/invoices/preview')->assertStatus(201);
    $this->postJson('/invoices/preview')->assertStatus(201);

    expect(AttributedController::$runs)->toBe(2);
})->skip(! class_exists(Middleware::class), 'Controller middleware attributes need Laravel 13.');

it('takes a fingerprint filter built with new in the attribute', function (): void {
    $this->postJson('/invoices/pay', ['amount' => 5, 'client_ts' => 1], ['Idempotency-Key' => 'p1'])->assertStatus(201);
    $this->postJson('/invoices/pay', ['amount' => 5, 'client_ts' => 2], ['Idempotency-Key' => 'p1'])->assertHeader('Idempotency-Replayed', 'true');

    expect(AttributedController::$runs)->toBe(1);
})->skip(! class_exists(Middleware::class), 'Controller middleware attributes need Laravel 13.');

it('protects every action of a controller through the attribute on its class', function (): void {
    IdempotentController::$runs = 0;
    Route::post('/refunds', [IdempotentController::class, 'store']);
    Route::get('/refunds', [IdempotentController::class, 'index']);

    $this->postJson('/refunds', [], ['Idempotency-Key' => 'r1'])->assertStatus(201);
    $this->postJson('/refunds', [], ['Idempotency-Key' => 'r1'])->assertHeader('Idempotency-Replayed', 'true');
    $this->getJson('/refunds')->assertOk();

    expect(IdempotentController::$runs)->toBe(2);
})->skip(! class_exists(Middleware::class), 'Controller middleware attributes need Laravel 13.');
