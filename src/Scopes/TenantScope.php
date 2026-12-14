<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Contracts\TenantResolver;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;
use Vherbaut\Deja\Support\DejaConfig;

/** Scopes keys by tenant, through the TenantResolver class named by deja.scopes.tenant. */
final readonly class TenantScope implements ScopeResolver
{
    /**
     * Create the resolver.
     *
     * @param Container $container The container used to build the tenant resolver.
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private Container $container,
        private DejaConfig $config,
    ) {}

    /**
     * Resolve the tenant scope.
     *
     * @param Request $request The incoming request.
     * @return Scope The tenant scope.
     *
     * @throws InvalidConfiguration When no tenant resolver is configured.
     */
    public function resolve(Request $request): Scope
    {
        $resolver = $this->container->make($this->config->tenantResolver());

        if (! $resolver instanceof TenantResolver) {
            throw InvalidConfiguration::forKey('scopes.tenant', 'the class name of a '.TenantResolver::class);
        }

        return new Scope('tenant', (string) $resolver->tenantId($request));
    }
}
