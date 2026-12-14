<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use JsonException;
use Vherbaut\Deja\Enums\KeyFormat;
use Vherbaut\Deja\Exceptions\InvalidRouteOptions;

/** Per-route idempotency options, encodable as a middleware parameter so they survive route:cache. */
final readonly class RouteOptions
{
    /**
     * Create and validate route options; null means "use the configured default".
     *
     * @param bool|null $required Whether a missing key is rejected with 400.
     * @param int|null $ttl Seconds a completed result is kept.
     * @param int|null $lease Seconds a claim is held before another request may take it over.
     * @param string|null $scope A registered scope name or a ScopeResolver class name.
     * @param string|null $format The required key format, such as "uuid".
     * @param list<int|string> $store Statuses to store on this route.
     * @param list<int|string> $dontStore Statuses never to store on this route.
     * @param string|null $keyResolver A KeyResolver class name.
     * @param string|null $fingerprinter A Fingerprinter class name.
     * @param string|null $responsePolicy A ResponsePolicy class name.
     *
     * @throws InvalidRouteOptions When an option is invalid.
     */
    public function __construct(
        public ?bool $required = null,
        public ?int $ttl = null,
        public ?int $lease = null,
        public ?string $scope = null,
        public ?string $format = null,
        public array $store = [],
        public array $dontStore = [],
        public ?string $keyResolver = null,
        public ?string $fingerprinter = null,
        public ?string $responsePolicy = null,
    ) {
        if ($ttl !== null && $ttl < 1) {
            throw InvalidRouteOptions::because('ttl must be a positive number of seconds.');
        }

        if ($lease !== null && $lease < 1) {
            throw InvalidRouteOptions::because('lease must be a positive number of seconds.');
        }

        if ($format !== null && KeyFormat::tryFrom($format) === null) {
            throw InvalidRouteOptions::because("unknown key format [{$format}].");
        }

        foreach ([...$store, ...$dontStore] as $rule) {
            if (! is_int($rule) && preg_match('/^[1-5]xx$/', $rule) !== 1) {
                throw InvalidRouteOptions::because("invalid status rule [{$rule}].");
            }
        }
    }

    /**
     * Return the required key format, if any.
     *
     * @return KeyFormat|null The format, or null to use the configured default.
     */
    public function keyFormat(): ?KeyFormat
    {
        return $this->format === null ? null : KeyFormat::from($this->format);
    }

    /**
     * Encode the options as a base64url string safe for a middleware parameter.
     *
     * @return string The encoded options, empty when every option is the default.
     */
    public function encode(): string
    {
        $values = array_filter(
            get_object_vars($this),
            static fn (mixed $value): bool => $value !== null && $value !== [],
        );

        if ($values === []) {
            return '';
        }

        return rtrim(strtr(base64_encode(json_encode($values, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * Decode options produced by encode().
     *
     * @param string|null $encoded The middleware parameter.
     * @return self The decoded options.
     *
     * @throws InvalidRouteOptions When the parameter is malformed.
     */
    public static function decode(?string $encoded): self
    {
        if ($encoded === null || $encoded === '') {
            return new self;
        }

        $json = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($json === false) {
            throw InvalidRouteOptions::because('the middleware parameter is not valid base64url.');
        }

        try {
            $values = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidRouteOptions::because('the middleware parameter is not valid JSON.');
        }

        if (! is_array($values)) {
            throw InvalidRouteOptions::because('the middleware parameter must hold an object.');
        }

        return new self(
            required: self::bool($values, 'required'),
            ttl: self::int($values, 'ttl'),
            lease: self::int($values, 'lease'),
            scope: self::string($values, 'scope'),
            format: self::string($values, 'format'),
            store: self::rules($values, 'store'),
            dontStore: self::rules($values, 'dontStore'),
            keyResolver: self::string($values, 'keyResolver'),
            fingerprinter: self::string($values, 'fingerprinter'),
            responsePolicy: self::string($values, 'responsePolicy'),
        );
    }

    /**
     * Read an optional boolean option.
     *
     * @param array<mixed> $values The decoded options.
     * @param string $name The option name.
     * @return bool|null The value, or null when absent.
     *
     * @throws InvalidRouteOptions When the value has the wrong type.
     */
    private static function bool(array $values, string $name): ?bool
    {
        $value = $values[$name] ?? null;

        if ($value !== null && ! is_bool($value)) {
            throw InvalidRouteOptions::because("option [{$name}] must be a boolean.");
        }

        return $value;
    }

    /**
     * Read an optional integer option.
     *
     * @param array<mixed> $values The decoded options.
     * @param string $name The option name.
     * @return int|null The value, or null when absent.
     *
     * @throws InvalidRouteOptions When the value has the wrong type.
     */
    private static function int(array $values, string $name): ?int
    {
        $value = $values[$name] ?? null;

        if ($value !== null && ! is_int($value)) {
            throw InvalidRouteOptions::because("option [{$name}] must be an integer.");
        }

        return $value;
    }

    /**
     * Read an optional string option.
     *
     * @param array<mixed> $values The decoded options.
     * @param string $name The option name.
     * @return string|null The value, or null when absent.
     *
     * @throws InvalidRouteOptions When the value has the wrong type.
     */
    private static function string(array $values, string $name): ?string
    {
        $value = $values[$name] ?? null;

        if ($value !== null && ! is_string($value)) {
            throw InvalidRouteOptions::because("option [{$name}] must be a string.");
        }

        return $value;
    }

    /**
     * Read a list of status rules.
     *
     * @param array<mixed> $values The decoded options.
     * @param string $name The option name.
     * @return list<int|string> The rules, empty when absent.
     *
     * @throws InvalidRouteOptions When the value is not a list of rules.
     */
    private static function rules(array $values, string $name): array
    {
        $rules = $values[$name] ?? [];

        if (! is_array($rules) || ! array_is_list($rules)) {
            throw InvalidRouteOptions::because("option [{$name}] must be a list of status rules.");
        }

        $valid = [];

        foreach ($rules as $rule) {
            if (! is_int($rule) && ! is_string($rule)) {
                throw InvalidRouteOptions::because("option [{$name}] must be a list of status rules.");
            }

            $valid[] = $rule;
        }

        return $valid;
    }
}
