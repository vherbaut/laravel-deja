<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Extensions;

use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Scope;

/** A class based scope reading the team from a header. */
final class TeamScope implements ScopeResolver
{
    /**
     * Resolve the team scope.
     *
     * @param Request $request The request.
     * @return Scope The scope.
     */
    public function resolve(Request $request): Scope
    {
        return new Scope('team', (string) $request->header('X-Team'));
    }
}
