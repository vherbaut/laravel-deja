<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

it('renders a hidden field holding a fresh uuid', function (): void {
    $html = Blade::render('<form>@deja</form>');

    expect($html)->toMatch('/<input type="hidden" name="_deja_key" value="([0-9a-f-]{36})">/');
    preg_match('/value="([^"]+)"/', $html, $matches);
    expect(Str::isUuid($matches[1]))->toBeTrue()
        ->and(Blade::render('@deja'))->not->toBe(Blade::render('@deja'));
});

it('uses the configured input name', function (): void {
    config()->set('deja.input', 'idempotency_key');

    expect(Blade::render('@deja'))->toContain('name="idempotency_key"');
});
