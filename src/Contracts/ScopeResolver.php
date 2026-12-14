<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Illuminate\Http\Request;
use Vherbaut\Deja\Data\Scope;

/** Decides who owns the keys of a request, so that clients never share keys. */
interface ScopeResolver
{
    /**
     * Resolve the scope of the request.
     *
     * @param Request $request The incoming request.
     * @return Scope The scope type and identifier.
     */
    public function resolve(Request $request): Scope;
}
