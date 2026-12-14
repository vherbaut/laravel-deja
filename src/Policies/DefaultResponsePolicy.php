<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Policies;

use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Contracts\ResponsePolicy;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Data\StatusRules;
use Vherbaut\Deja\Support\DejaConfig;

/** Stores 2xx, 3xx and 4xx except 408, 409, 422 and 429 by default, with route rules taking precedence. */
final readonly class DefaultResponsePolicy implements ResponsePolicy
{
    /**
     * Create the policy.
     *
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private DejaConfig $config,
    ) {}

    /**
     * Tell whether the response status may be stored.
     *
     * @param Response $response The response produced by the route.
     * @param RouteOptions $options The route options.
     * @return bool True to store it.
     */
    public function shouldStore(Response $response, RouteOptions $options): bool
    {
        $rules = new StatusRules(
            globalStore: $this->config->statusStore(),
            globalDontStore: $this->config->statusDontStore(),
            routeStore: $options->store,
            routeDontStore: $options->dontStore,
        );

        return $rules->allows($response->getStatusCode());
    }
}
