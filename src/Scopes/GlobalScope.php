<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Scope;

/** Shares keys between every client; only safe with random keys and non personal data. */
final readonly class GlobalScope implements ScopeResolver
{
    /**
     * Resolve the global scope.
     *
     * @param Request $request The incoming request.
     * @return Scope The global scope.
     */
    public function resolve(Request $request): Scope
    {
        return new Scope('global', null);
    }
}
