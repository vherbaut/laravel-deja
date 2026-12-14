<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

/** The replayable outcome of a completed execution: status, headers and body. */
final readonly class StoredResult
{
    /**
     * Create a stored result.
     *
     * @param int $status The HTTP status code.
     * @param array<string, list<string|null>> $headers The headers to replay, keyed by name.
     * @param string $body The raw response body.
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}

    /**
     * Rebuild a header map from untrusted storage, dropping anything that is not a list of strings.
     *
     * @param array<mixed> $headers The decoded headers.
     * @return array<string, list<string|null>> The clean header map.
     */
    public static function headersFrom(array $headers): array
    {
        $clean = [];

        foreach ($headers as $name => $values) {
            if (! is_string($name) || ! is_array($values)) {
                continue;
            }

            $clean[$name] = array_values(array_filter(
                $values,
                static fn (mixed $value): bool => is_string($value) || $value === null,
            ));
        }

        return $clean;
    }
}
