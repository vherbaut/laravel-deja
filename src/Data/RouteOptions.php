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
     * @param list<int|string> $store
     * @param list<int|string> $dontStore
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

    public function keyFormat(): ?KeyFormat
    {
        return $this->format === null ? null : KeyFormat::from($this->format);
    }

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
     * @param array<mixed> $values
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
     * @param array<mixed> $values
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
     * @param array<mixed> $values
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
     * @param array<mixed> $values
     * @return list<int|string>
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
