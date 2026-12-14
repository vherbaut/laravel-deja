<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;
use Vherbaut\Deja\Support\DejaConfig;

/**
 * Scopes keys by API token, so two tokens of one user never share keys.
 *
 * The token comes from currentAccessToken() (Sanctum) or token() (Passport) and must be an Eloquent model.
 * Requests without an identifiable token, such as Sanctum SPA requests, use the configured fallback.
 */
final readonly class TokenScope implements ScopeResolver
{
    /**
     * Create the resolver.
     *
     * @param AuthFactory $auth The authentication manager.
     * @param DejaConfig $config The package configuration.
     * @param UserScope $user The user scope, used as the default fallback.
     */
    public function __construct(
        private AuthFactory $auth,
        private DejaConfig $config,
        private UserScope $user,
    ) {}

    /**
     * Resolve the token scope, or the configured fallback.
     *
     * @param Request $request The incoming request.
     * @return Scope The token scope, or the user, ip or global scope.
     *
     * @throws AuthenticationException When no token is found and no fallback is configured.
     * @throws InvalidConfiguration When a bearer token reaches a session guard, which cannot read it.
     */
    public function resolve(Request $request): Scope
    {
        $id = $this->tokenId();

        if ($id !== null) {
            return new Scope('token', $id);
        }

        $this->ensureGuardCanReadBearerTokens($request);

        return match ($this->config->tokenFallback()) {
            'user' => $this->user->resolve($request),
            'ip' => (new IpScope)->resolve($request),
            'global' => (new GlobalScope)->resolve($request),
            default => throw new AuthenticationException('laravel-deja scopes keys by API token and this request has none.'),
        };
    }

    /**
     * Find the identifier of the token the request is authenticated with.
     *
     * @return string|null The token key, or null when there is no identifiable token.
     */
    private function tokenId(): ?string
    {
        $user = $this->auth->guard($this->config->tokenGuard())->user();

        $token = match (true) {
            $user === null => null,
            method_exists($user, 'currentAccessToken') => $user->currentAccessToken(),
            method_exists($user, 'token') => $user->token(),
            default => null,
        };

        $key = $token instanceof Model ? $token->getKey() : null;

        return is_scalar($key) ? (string) $key : null;
    }

    /**
     * Refuse to fall back when a bearer token was sent to a session guard, which never reads it.
     *
     * Without this check, a route missing auth:sanctum would silently scope every token by user or IP address.
     *
     * @param Request $request The request.
     *
     * @return void
     *
     * @throws InvalidConfiguration When the request carries a bearer token and the guard is a session guard.
     */
    private function ensureGuardCanReadBearerTokens(Request $request): void
    {
        $guard = $this->auth->guard($this->config->tokenGuard());

        if ($request->bearerToken() !== null && $guard instanceof SessionGuard) {
            throw InvalidConfiguration::bearerTokenOnSessionGuard($this->config->tokenGuard() ?? 'default');
        }
    }
}
