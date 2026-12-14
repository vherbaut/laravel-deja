<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Scope;

/** Scopes keys by client IP address, as seen through the trusted proxies. */
final readonly class IpScope implements ScopeResolver
{
    /**
     * Resolve the IP scope.
     *
     * @param Request $request The incoming request.
     * @return Scope The ip scope.
     */
    public function resolve(Request $request): Scope
    {
        return new Scope('ip', $request->ip());
    }
}
