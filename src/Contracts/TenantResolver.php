<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Illuminate\Http\Request;

/** Identifies the tenant of a request for the built-in tenant scope. */
interface TenantResolver
{
    /**
     * Identify the tenant of the request.
     *
     * @param Request $request The incoming request.
     * @return string|int The tenant identifier.
     */
    public function tenantId(Request $request): string|int;
}
