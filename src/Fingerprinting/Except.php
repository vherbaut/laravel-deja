<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Fingerprinting;

use Illuminate\Support\Arr;

/** Leaves the listed fields out of the fingerprint, such as client timestamps or trace identifiers. */
final readonly class Except extends FieldFilter
{
    /**
     * Return the name the filter is encoded under in route options.
     *
     * @return string The kind.
     */
    public static function kind(): string
    {
        return 'except';
    }

    /**
     * Remove the listed fields.
     *
     * @param array<mixed> $data The query, body or files.
     * @return array<mixed> The data without the listed fields.
     */
    public function apply(array $data): array
    {
        return Arr::except($data, $this->fields);
    }
}
