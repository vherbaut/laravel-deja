<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Exceptions\UnknownScope;

/** Maps scope names to resolvers: the built-in user, token, tenant, ip and global scopes, and the ones the application registers. */
final class ScopeRegistry
{
    /** @var array<string, class-string<ScopeResolver>|Closure(Request): mixed> */
    private array $scopes = [
        'user' => UserScope::class,
        'ip' => IpScope::class,
        'global' => GlobalScope::class,
        'token' => TokenScope::class,
        'tenant' => TenantScope::class,
    ];

    /**
     * Create the registry.
     *
     * @param Container $container The container used to build resolver classes.
     */
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * Register a named scope.
     *
     * @param string $name The scope name, used in route options and as the stored scope type.
     * @param class-string<ScopeResolver>|Closure(Request): mixed $resolver A resolver class or a closure.
     * @return void
     */
    public function register(string $name, string|Closure $resolver): void
    {
        $this->scopes[$name] = $resolver;
    }

    /**
     * Find the resolver of a scope name or class.
     *
     * @param string $name A registered name or the class name of a ScopeResolver.
     * @return ScopeResolver The resolver.
     *
     * @throws UnknownScope When the name is neither registered nor a ScopeResolver class.
     */
    public function resolver(string $name): ScopeResolver
    {
        $resolver = $this->scopes[$name] ?? $name;

        if ($resolver instanceof Closure) {
            return new ClosureScope($name, $resolver);
        }

        if (! is_a($resolver, ScopeResolver::class, true)) {
            throw UnknownScope::named($name, array_keys($this->scopes));
        }

        $instance = $this->container->make($resolver);

        if (! $instance instanceof ScopeResolver) {
            throw UnknownScope::named($name, array_keys($this->scopes));
        }

        return $instance;
    }
}
