<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Keys;

use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\KeyResolver;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Support\DejaConfig;

/** Reads the key from the Idempotency-Key header, then from the input field filled by @deja. */
final readonly class HeaderOrInputKeyResolver implements KeyResolver
{
    /**
     * Create the resolver.
     *
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private DejaConfig $config,
    ) {}

    /**
     * Read the header first, then the input field.
     *
     * @param Request $request The incoming request.
     * @param RouteOptions $options The route options.
     * @return string|null The key, or null when neither carries one.
     */
    public function resolve(Request $request, RouteOptions $options): ?string
    {
        $header = $request->headers->get($this->config->header());

        if (is_string($header)) {
            return $header;
        }

        $input = $request->input($this->config->input());

        return is_string($input) ? $input : null;
    }
}
