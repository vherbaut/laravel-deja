<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vherbaut\Deja\Exceptions\UnknownScope;
use Vherbaut\Deja\Facades\Deja;

beforeEach(function (): void {
    $this->defineCacheRoutes(<<<'PHP'
<?php

use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Http\Middleware\Idempotent;

Route::post('/teams/invoices', fn () => response()->json(['at' => microtime(true)], 201))
    ->middleware(Idempotent::using(scope: 'team', ttl: 120, dontStore: [418]));

Route::post('/typo', fn () => response()->json([], 201))
    ->middleware(Idempotent::using(scope: 'teem'));
PHP);

    Deja::scope('team', fn (Request $request): string => (string) $request->header('X-Team'));
});

it('keeps route options and named scopes after route:cache', function (): void {
    expect($this->app->routesAreCached())->toBeTrue();
    $this->freezeTime();

    $first = $this->postJson('/teams/invoices', [], ['Idempotency-Key' => 'inv-1', 'X-Team' => 'blue']);
    $replay = $this->postJson('/teams/invoices', [], ['Idempotency-Key' => 'inv-1', 'X-Team' => 'blue']);
    $other = $this->postJson('/teams/invoices', [], ['Idempotency-Key' => 'inv-1', 'X-Team' => 'red']);

    expect($replay->getContent())->toBe($first->getContent())
        ->and($replay->headers->get('Idempotency-Replayed'))->toBe('true')
        ->and($other->headers->has('Idempotency-Replayed'))->toBeFalse();

    $this->assertDatabaseHas('deja_keys', ['scope_type' => 'team', 'scope_id' => 'blue']);
    $row = DB::table('deja_keys')->where('scope_id', 'blue')->first();
    expect($row->expires_at - $row->created_at)->toBe(120);
});

it('names the unknown scope and the registered ones', function (): void {
    $this->withoutExceptionHandling();

    $this->postJson('/typo', [], ['Idempotency-Key' => 'x']);
})->throws(UnknownScope::class, 'Unknown laravel-deja scope [teem]. Registered scopes: global, ip, team, tenant, token, user.');
