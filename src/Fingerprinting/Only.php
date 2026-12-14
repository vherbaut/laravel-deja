<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Fingerprinting;

use Illuminate\Support\Arr;

/** Fingerprints only the listed fields; every other field may change without a 422. */
final readonly class Only extends FieldFilter
{
    /**
     * Return the name the filter is encoded under in route options.
     *
     * @return string The kind.
     */
    public static function kind(): string
    {
        return 'only';
    }

    /**
     * Keep the listed fields.
     *
     * @param array<mixed> $data The query, body or files.
     * @return array<mixed> The listed fields that are present.
     */
    public function apply(array $data): array
    {
        $kept = [];

        foreach ($this->fields as $field) {
            if (Arr::has($data, $field)) {
                Arr::set($kept, $field, Arr::get($data, $field));
            }
        }

        return $kept;
    }
}
