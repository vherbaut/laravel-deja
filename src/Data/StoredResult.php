<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

/** The replayable outcome of a completed execution: status, headers, body, and the cookies and flash data to restore. */
final readonly class StoredResult
{
    /**
     * Create a stored result.
     *
     * @param int $status The HTTP status code.
     * @param array<string, list<string|null>> $headers The headers to replay, keyed by name.
     * @param string $body The body as stored, compressed when $encoding says so.
     * @param string|null $encoding "gzip" when the body is stored compressed, null otherwise.
     * @param list<string> $cookies The Set-Cookie values to replay.
     * @param array<string, mixed> $flash The session flash data to restore, JSON values only.
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public ?string $encoding = null,
        public array $cookies = [],
        public array $flash = [],
    ) {}

    /**
     * Export the result as scalars, with the body in base64 so it survives JSON.
     *
     * @return array{status: int, headers: array<string, list<string|null>>, body: string, meta: array<string, mixed>} The result fields.
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'headers' => $this->headers,
            'body' => base64_encode($this->body),
            'meta' => $this->meta(),
        ];
    }

    /**
     * Return the encoding, cookies and flash data, leaving out empty ones.
     *
     * @return array<string, mixed> The metadata.
     */
    public function meta(): array
    {
        return array_filter(
            ['encoding' => $this->encoding, 'cookies' => $this->cookies, 'flash' => $this->flash],
            static fn (mixed $value): bool => $value !== null && $value !== [],
        );
    }

    /**
     * Rebuild a result exported by toArray().
     *
     * @param array<mixed> $data The exported fields.
     * @return self|null The result, or null when the data is malformed.
     */
    public static function fromArray(array $data): ?self
    {
        if (! is_int($data['status'] ?? null) || ! is_array($data['headers'] ?? null) || ! is_string($data['body'] ?? null)) {
            return null;
        }

        $body = base64_decode($data['body'], true);

        if ($body === false) {
            return null;
        }

        return self::withMeta($data['status'], self::headersFrom($data['headers']), $body, is_array($data['meta'] ?? null) ? $data['meta'] : []);
    }

    /**
     * Build a result from its stored parts, dropping malformed metadata.
     *
     * @param int $status The HTTP status code.
     * @param array<string, list<string|null>> $headers The headers.
     * @param string $body The body as stored.
     * @param array<mixed> $meta The decoded metadata.
     * @return self The result.
     */
    public static function withMeta(int $status, array $headers, string $body, array $meta): self
    {
        $cookies = is_array($meta['cookies'] ?? null) ? array_values(array_filter($meta['cookies'], is_string(...))) : [];
        $flash = is_array($meta['flash'] ?? null) ? $meta['flash'] : [];

        return new self(
            status: $status,
            headers: $headers,
            body: $body,
            encoding: is_string($meta['encoding'] ?? null) ? $meta['encoding'] : null,
            cookies: $cookies,
            flash: array_filter($flash, is_string(...), ARRAY_FILTER_USE_KEY),
        );
    }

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
