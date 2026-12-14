<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Support;

/** Tells which values survive a JSON round trip unchanged: null, finite scalars and arrays of them. */
final class JsonValue
{
    /**
     * Tell whether a value survives a JSON round trip unchanged.
     *
     * @param mixed $value The value.
     * @return bool True for null, finite scalars and arrays of them.
     */
    public static function isPlain(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isPlain($item)) {
                    return false;
                }
            }

            return true;
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        return $value === null || is_scalar($value);
    }
}
