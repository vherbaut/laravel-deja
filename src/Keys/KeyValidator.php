<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Keys;

use Illuminate\Support\Str;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Enums\KeyFormat;
use Vherbaut\Deja\Support\DejaConfig;

/** Checks a client key: printable ASCII, bounded length, and optionally a UUID. */
final readonly class KeyValidator
{
    /**
     * Create the validator.
     *
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private DejaConfig $config,
    ) {}

    /**
     * Tell whether the key is acceptable for the route.
     *
     * @param string $key The client key.
     * @param RouteOptions $options The route options.
     * @return bool True when the key is valid.
     */
    public function isValid(string $key, RouteOptions $options): bool
    {
        if ($key === '' || strlen($key) > $this->config->maxLength()) {
            return false;
        }

        if (preg_match('/^[\x20-\x7E]+$/', $key) !== 1) {
            return false;
        }

        $format = $options->keyFormat() ?? $this->config->format();

        return $format !== KeyFormat::Uuid || Str::isUuid($key);
    }
}
