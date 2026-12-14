<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Fingerprinting;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Vherbaut\Deja\Contracts\Fingerprinter;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Support\DejaConfig;

/** Fingerprints method, host, real path, normalized query, normalized payload and media type with xxh128. */
final readonly class RequestFingerprinter implements Fingerprinter
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Create the fingerprinter.
     *
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private DejaConfig $config,
    ) {}

    /**
     * Compute the fingerprint of the request.
     *
     * @param Request $request The incoming request.
     * @param RouteOptions $options The route options.
     * @return string A 32 character xxh128 hash.
     */
    public function fingerprint(Request $request, RouteOptions $options): string
    {
        $skip = array_flip([$this->config->input(), ...$this->config->fingerprintExcept()]);

        return hash('xxh128', json_encode([
            $request->getMethod(),
            strtolower($request->getHost()),
            $request->getPathInfo(),
            self::normalize(array_diff_key($request->query->all(), $skip)),
            $this->payloadHash($request, $skip),
            $this->mediaType($request),
        ], self::JSON_FLAGS));
    }

    /**
     * Hash the body: decoded and sorted for JSON, fields and file contents for forms, raw bytes otherwise.
     *
     * @param Request $request The incoming request.
     * @param array<string, int> $skip Top level fields to leave out, as keys.
     * @return string The payload hash.
     */
    private function payloadHash(Request $request, array $skip): string
    {
        $mediaType = $this->mediaType($request);

        if ($request->isJson()) {
            $decoded = json_decode($request->getContent(), true, 512, JSON_BIGINT_AS_STRING);

            if (is_array($decoded)) {
                return hash('xxh128', json_encode(self::normalize(array_diff_key($decoded, $skip)), self::JSON_FLAGS));
            }
        }

        if (str_contains($mediaType, 'form')) {
            return hash('xxh128', json_encode([
                self::normalize(array_diff_key($request->request->all(), $skip)),
                self::describeFiles($request->files->all()),
            ], self::JSON_FLAGS));
        }

        return hash('xxh128', $request->getContent());
    }

    /**
     * Return the media type without parameters such as charset.
     *
     * @param Request $request The incoming request.
     * @return string The lower-cased media type, empty when absent.
     */
    private function mediaType(Request $request): string
    {
        $contentType = (string) $request->headers->get('Content-Type', '');

        return strtolower(trim(explode(';', $contentType)[0]));
    }

    /**
     * Sort maps by key recursively; lists keep their order.
     *
     * @param array<mixed> $value The value to normalize.
     * @return array<mixed> The normalized value.
     */
    private static function normalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::normalize($item);
            }
        }

        return $value;
    }

    /**
     * Describe uploaded files by field, client name, client mime type, size and content hash.
     *
     * @param array<mixed> $files The uploaded files, possibly nested.
     * @return array<mixed> The sorted descriptions.
     */
    private static function describeFiles(array $files): array
    {
        $described = [];

        foreach ($files as $field => $file) {
            $described[$field] = match (true) {
                $file instanceof UploadedFile => [
                    $file->getClientOriginalName(),
                    $file->getClientMimeType(),
                    $file->getSize(),
                    hash_file('xxh128', $file->getPathname()),
                ],
                is_array($file) => self::describeFiles($file),
                default => null,
            };
        }

        return self::normalize($described);
    }
}
