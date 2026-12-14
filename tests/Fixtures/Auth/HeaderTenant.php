<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Auth;

use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\TenantResolver;

/** Reads the tenant from the X-Tenant header. */
final class HeaderTenant implements TenantResolver
{
    /**
     * Read the tenant identifier.
     *
     * @param Request $request The incoming request.
     * @return string The tenant identifier.
     */
    public function tenantId(Request $request): string
    {
        return (string) $request->header('X-Tenant');
    }
}
