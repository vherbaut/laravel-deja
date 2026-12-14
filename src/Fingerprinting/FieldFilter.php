<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Fingerprinting;

use InvalidArgumentException;

/** Selects the input fields that take part in the fingerprint, in dot notation, for the query, the body and uploaded files. */
abstract readonly class FieldFilter
{
    /**
     * Create the filter.
     *
     * @param list<string> $fields The fields, in dot notation such as "meta.trace" or "items.0.price".
     *
     * @throws InvalidArgumentException When a field is empty.
     */
    final public function __construct(
        public array $fields,
    ) {
        foreach ($fields as $field) {
            if ($field === '') {
                throw new InvalidArgumentException('laravel-deja fingerprint filters need non empty field names.');
            }
        }
    }

    /**
     * Return the name the filter is encoded under in route options.
     *
     * @return string "only" or "except".
     */
    abstract public static function kind(): string;

    /**
     * Filter input data.
     *
     * @param array<mixed> $data The query, body or files.
     * @return array<mixed> The data that takes part in the fingerprint.
     */
    abstract public function apply(array $data): array;
}
