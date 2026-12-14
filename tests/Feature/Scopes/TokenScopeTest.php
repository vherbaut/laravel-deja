<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;
use Vherbaut\Deja\Scopes\ScopeRegistry;
use Vherbaut\Deja\Tests\Fixtures\Auth\AccessToken;
use Vherbaut\Deja\Tests\Fixtures\Auth\TokenUser;

/**
 * Resolve the token scope of a request from 10.0.0.1.
 *
 * @return Scope The scope.
 */
function tokenScope(): Scope
{
    return app(ScopeRegistry::class)->resolver('token')->resolve(Request::create('/', 'POST', server: ['REMOTE_ADDR' => '10.0.0.1']));
}

/**
 * Authenticate a token user.
 *
 * @param object|null $token The token the user is authenticated with.
 * @return void
 */
function actingWithToken(?object $token): void
{
    test()->actingAs((new TokenUser)->forceFill(['id' => 7])->withAccessToken($token));
}

it('scopes keys by the API token of the request', function (): void {
    actingWithToken((new AccessToken)->forceFill(['id' => 42]));

    expect(tokenScope())->toEqual(new Scope('token', '42'));
});

it('falls back to the user scope when the token cannot be identified', function (?object $token): void {
    actingWithToken($token);

    expect(tokenScope())->toEqual(new Scope('user', '7'));
})->with([
    'no token' => [null],
    'transient token' => [new stdClass],
]);

it('follows the configured fallback for requests without a token', function (): void {
    config()->set('deja.scopes.token.fallback', 'ip');

    expect(tokenScope())->toEqual(new Scope('ip', '10.0.0.1'));
});

it('rejects requests without a token when no fallback is configured', function (): void {
    config()->set('deja.scopes.token.fallback');
    actingWithToken(null);

    tokenScope();
})->throws(AuthenticationException::class);

it('refuses an unknown token fallback', function (): void {
    config()->set('deja.scopes.token.fallback', 'team');

    tokenScope();
})->throws(InvalidConfiguration::class, 'deja.scopes.token.fallback');

/**
 * Resolve the token scope of a request carrying a bearer token.
 *
 * @return Scope The scope.
 */
function bearerTokenScope(): Scope
{
    $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_AUTHORIZATION' => 'Bearer 1|secret']);

    return app(ScopeRegistry::class)->resolver('token')->resolve($request);
}

it('refuses to fall back when a bearer token reaches a session guard that cannot read it', function (): void {
    bearerTokenScope();
})->throws(InvalidConfiguration::class, 'auth:sanctum');

it('falls back as usual when a token guard finds no token for the bearer', function (): void {
    Auth::viaRequest('bearer-test', fn (): null => null);
    config()->set('auth.guards.tokens', ['driver' => 'bearer-test']);
    config()->set('deja.scopes.token.guard', 'tokens');
    config()->set('deja.scopes.token.fallback', 'ip');

    expect(bearerTokenScope())->toEqual(new Scope('ip', '10.0.0.1'));
});

it('names the guard to fix in the error', function (): void {
    bearerTokenScope();
})->throws(InvalidConfiguration::class, 'token scope read the [default] session guard');
