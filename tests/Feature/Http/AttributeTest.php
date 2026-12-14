<?php

declare(strict_types=1);

use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Tests\Fixtures\Http\AttributedController;

beforeEach(function (): void {
    AttributedController::$runs = 0;
    Route::post('/invoices', [AttributedController::class, 'store']);
    Route::post('/invoices/preview', [AttributedController::class, 'preview']);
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
