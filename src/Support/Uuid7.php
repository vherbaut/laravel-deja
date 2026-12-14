<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Support;

use Illuminate\Support\Facades\Date;

/** Generates RFC 9562 version 7 uuids: the unix time in milliseconds followed by random bits. */
final class Uuid7
{
    /**
     * Generate a uuid that sorts by creation time.
     *
     * @return string The uuid, lowercase with dashes.
     */
    public static function generate(): string
    {
        $bytes = substr(pack('J', Date::now()->getTimestampMs()), 2).random_bytes(10);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
