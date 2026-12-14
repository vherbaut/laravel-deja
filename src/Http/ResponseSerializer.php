<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Http\Response as IlluminateResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnexpectedValueException;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\NotStorableReason;
use Vherbaut\Deja\Support\DejaConfig;

/** Converts responses to stored results and back: strips headers, enforces the size limit, compresses, keeps cookies and flash data. */
final readonly class ResponseSerializer
{
    /**
     * Create the serializer.
     *
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private DejaConfig $config,
    ) {}

    /**
     * Capture a response for replay.
     *
     * @param Response $response The response produced by the route.
     * @param array<string, mixed> $flash The session data flashed by the route, replayed when replay_flash is on.
     * @return StoredResult|NotStorableReason The stored result, or why the response cannot be stored.
     */
    public function toStoredResult(Response $response, array $flash = []): StoredResult|NotStorableReason
    {
        if ($response instanceof StreamedResponse) {
            return NotStorableReason::Stream;
        }

        $content = $response->getContent();

        if ($response instanceof BinaryFileResponse || $content === false) {
            return NotStorableReason::File;
        }

        $limit = $this->config->maxBodyBytes();

        if ($limit !== null && strlen($content) > $limit) {
            return NotStorableReason::TooLarge;
        }

        [$body, $encoding] = $this->compress($content);

        return new StoredResult(
            status: $response->getStatusCode(),
            headers: $this->headers($response),
            body: $body,
            encoding: $encoding,
            cookies: $this->config->replayCookies() ? array_map(strval(...), $response->headers->getCookies()) : [],
            flash: $this->config->replayFlash() ? $flash : [],
        );
    }

    /**
     * Rebuild a response from a stored result, marked as replayed.
     *
     * @param StoredResult $result The stored result.
     * @return IlluminateResponse The replayed response.
     *
     * @throws UnexpectedValueException When a compressed body cannot be decompressed.
     */
    public function toResponse(StoredResult $result): IlluminateResponse
    {
        $response = new IlluminateResponse(self::decompress($result), $result->status, $result->headers);
        $response->headers->set($this->config->replayHeader(), 'true');

        foreach ($result->cookies as $cookie) {
            $response->headers->setCookie(Cookie::fromString($cookie));
        }

        return $response;
    }

    /**
     * Keep the headers to replay, without Date, Set-Cookie and the configured ones.
     *
     * @param Response $response The response.
     * @return array<string, list<string|null>> The headers.
     */
    private function headers(Response $response): array
    {
        $stripped = array_map(strtolower(...), ['Date', ...$this->config->stripHeaders()]);
        $headers = [];

        foreach (StoredResult::headersFrom($response->headers->allPreserveCaseWithoutCookies()) as $name => $values) {
            if (! in_array(strtolower($name), $stripped, true)) {
                $headers[$name] = $values;
            }
        }

        return $headers;
    }

    /**
     * Compress a body above the configured threshold.
     *
     * @param string $content The body.
     * @return array{0: string, 1: string|null} The stored body and its encoding.
     */
    private function compress(string $content): array
    {
        $threshold = $this->config->compressOverBytes();

        if ($threshold === null || strlen($content) <= $threshold || ! function_exists('gzencode')) {
            return [$content, null];
        }

        $compressed = gzencode($content);

        return $compressed === false ? [$content, null] : [$compressed, 'gzip'];
    }

    /**
     * Return the original body of a stored result.
     *
     * @param StoredResult $result The stored result.
     * @return string The body.
     *
     * @throws UnexpectedValueException When the body cannot be decompressed.
     */
    private static function decompress(StoredResult $result): string
    {
        if ($result->encoding === null) {
            return $result->body;
        }

        $body = $result->encoding === 'gzip' && function_exists('gzdecode') ? @gzdecode($result->body) : false;

        if ($body === false) {
            throw new UnexpectedValueException("laravel-deja cannot decode a stored body encoded with [{$result->encoding}].");
        }

        return $body;
    }
}
