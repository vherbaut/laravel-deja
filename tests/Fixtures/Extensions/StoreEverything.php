<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Extensions;

use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Contracts\ResponsePolicy;
use Vherbaut\Deja\Data\RouteOptions;

/** A response policy that stores every status, 5xx included. */
final class StoreEverything implements ResponsePolicy
{
    /**
     * Store every response.
     *
     * @param Response $response The response.
     * @param RouteOptions $options The route options.
     * @return bool Always true.
     */
    public function shouldStore(Response $response, RouteOptions $options): bool
    {
        return true;
    }
}
