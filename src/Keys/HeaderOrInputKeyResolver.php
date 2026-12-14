<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Keys;

use Illuminate\Http\Request;
use Vherbaut\Deja\Contracts\KeyResolver;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Support\DejaConfig;

/** Reads the key from the Idempotency-Key header, then from the input field filled by @deja, or from the header and field the route names. */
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
     * Read the header first, then the input field; a route naming its own header or field reads only those.
     *
     * @param Request $request The incoming request.
     * @param RouteOptions $options The route options.
     * @return string|null The key, or null when neither carries one.
     */
    public function resolve(Request $request, RouteOptions $options): ?string
    {
        $custom = $options->keyHeader !== null || $options->keyInput !== null;
        $headerName = $custom ? $options->keyHeader : $this->config->header();
        $inputName = $custom ? $options->keyInput : $this->config->input();

        $header = $headerName === null ? null : $request->headers->get($headerName);

        if (is_string($header)) {
            return $header;
        }

        $input = $inputName === null ? null : $request->input($inputName);

        return is_string($input) ? $input : null;
    }
}
