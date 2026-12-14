<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;
use Vherbaut\Deja\Facades\Deja;
use Vherbaut\Deja\Scopes\ScopeRegistry;
use Vherbaut\Deja\Tests\Fixtures\Auth\HeaderTenant;

/**
 * Resolve the tenant scope of a request for the acme tenant.
 *
 * @return Scope The scope.
 */
function tenantScope(): Scope
{
    return app(ScopeRegistry::class)->resolver('tenant')->resolve(Request::create('/', 'POST', server: ['HTTP_X_TENANT' => 'acme']));
}

it('scopes keys by the tenant of the configured resolver', function (): void {
    config()->set('deja.scopes.tenant', HeaderTenant::class);

    expect(tenantScope())->toEqual(new Scope('tenant', 'acme'));
});

it('prefers a tenant scope registered on the facade', function (): void {
    config()->set('deja.scopes.tenant', HeaderTenant::class);
    Deja::scope('tenant', fn (Request $request): string => 'from-closure');

    expect(tenantScope())->toEqual(new Scope('tenant', 'from-closure'));
});

it('explains how to configure the tenant scope when it is missing', function (): void {
    tenantScope();
})->throws(InvalidConfiguration::class, "Deja::scope('tenant'");

it('refuses a tenant resolver that does not implement the contract', function (): void {
    config()->set('deja.scopes.tenant', stdClass::class);

    tenantScope();
})->throws(InvalidConfiguration::class, 'deja.scopes.tenant');
