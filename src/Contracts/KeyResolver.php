<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Illuminate\Http\Request;
use Vherbaut\Deja\Data\RouteOptions;

/** Finds the client idempotency key in a request. */
interface KeyResolver
{
    /**
     * Read the client key from the request.
     *
     * @param Request $request The incoming request.
     * @param RouteOptions $options The route options.
     * @return string|null The key, or null when the request carries none.
     */
    public function resolve(Request $request, RouteOptions $options): ?string;
}
