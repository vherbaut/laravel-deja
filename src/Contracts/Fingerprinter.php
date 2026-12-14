<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Illuminate\Http\Request;
use Vherbaut\Deja\Data\RouteOptions;

/** Summarises a request so that a reused key with a different request is detected. */
interface Fingerprinter
{
    /**
     * Compute the fingerprint of the request.
     *
     * @param Request $request The incoming request.
     * @param RouteOptions $options The route options.
     * @return string The fingerprint, at most 128 characters.
     */
    public function fingerprint(Request $request, RouteOptions $options): string;
}
