<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Http\Response as IlluminateResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Support\DejaConfig;

/** Converts responses to stored results and back, leaving out Date, Set-Cookie and the configured headers. */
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
     * @return StoredResult|null The stored result, or null when the response is a stream or a file.
     */
    public function toStoredResult(Response $response): ?StoredResult
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return null;
        }

        $content = $response->getContent();

        if ($content === false) {
            return null;
        }

        $stripped = array_map(strtolower(...), ['Date', ...$this->config->stripHeaders()]);
        $headers = [];

        foreach (StoredResult::headersFrom($response->headers->allPreserveCaseWithoutCookies()) as $name => $values) {
            if (! in_array(strtolower($name), $stripped, true)) {
                $headers[$name] = $values;
            }
        }

        return new StoredResult($response->getStatusCode(), $headers, $content);
    }

    /**
     * Rebuild a response from a stored result, marked as replayed.
     *
     * @param StoredResult $result The stored result.
     * @return IlluminateResponse The replayed response.
     */
    public function toResponse(StoredResult $result): IlluminateResponse
    {
        $response = new IlluminateResponse($result->body, $result->status, $result->headers);
        $response->headers->set($this->config->replayHeader(), 'true');

        return $response;
    }
}
