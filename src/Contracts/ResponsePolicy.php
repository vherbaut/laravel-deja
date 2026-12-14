<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Data\RouteOptions;

/** Decides whether a response is stored for replay or released so the client may retry. */
interface ResponsePolicy
{
    /**
     * Tell whether the response must be stored.
     *
     * @param Response $response The response produced by the route.
     * @param RouteOptions $options The route options.
     * @return bool True to store and replay it, false to release the key.
     */
    public function shouldStore(Response $response, RouteOptions $options): bool;
}
