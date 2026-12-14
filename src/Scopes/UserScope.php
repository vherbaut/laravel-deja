<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Support\DejaConfig;

/** Scopes keys by authenticated user, with an explicit and recorded fallback for guests. */
final readonly class UserScope implements ScopeResolver
{
    /**
     * Create the resolver.
     *
     * @param AuthFactory $auth The authentication manager.
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private AuthFactory $auth,
        private DejaConfig $config,
    ) {}

    /**
     * Resolve the user scope, or the configured guest fallback.
     *
     * @param Request $request The incoming request.
     * @return Scope The user scope, or the ip or global scope for guests.
     *
     * @throws AuthenticationException When the request is a guest and no fallback is configured.
     */
    public function resolve(Request $request): Scope
    {
        $user = $this->auth->guard($this->config->userGuard())->user();

        if ($user !== null) {
            $id = $user->getAuthIdentifier();

            return new Scope('user', is_scalar($id) ? (string) $id : null);
        }

        return match ($this->config->guestFallback()) {
            'ip' => (new IpScope)->resolve($request),
            'global' => (new GlobalScope)->resolve($request),
            default => throw new AuthenticationException('laravel-deja scopes keys by user and this request is not authenticated.'),
        };
    }
}
