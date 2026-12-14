<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Enums;

/** The errors laravel-deja answers with, each mapped to its HTTP status. */
enum ProblemType: string
{
    case MissingKey = 'missing-key';
    case InvalidKey = 'invalid-key';
    case FingerprintMismatch = 'fingerprint-mismatch';
    case KeyInProgress = 'key-in-progress';

    /**
     * Return the HTTP status of the problem.
     *
     * @return int The status code.
     */
    public function status(): int
    {
        return match ($this) {
            self::MissingKey, self::InvalidKey => 400,
            self::FingerprintMismatch => 422,
            self::KeyInProgress => 409,
        };
    }

    /**
     * Return the translation key prefix of the problem.
     *
     * @return string The prefix under "deja::errors".
     */
    public function translationKey(): string
    {
        return str_replace('-', '_', $this->value);
    }
}
