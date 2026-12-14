<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use JsonException;

/** A client key bound to its scope and to the real request target, with its storage hash. */
final readonly class IdempotencyKey
{
    public string $hash;

    /**
     * Create the key and compute its sha256 storage hash over an unambiguous JSON list.
     *
     * @param Scope $scope The scope that owns the key.
     * @param string $method The HTTP method, or a pseudo method outside HTTP.
     * @param string $host The real request host.
     * @param string $path The real request path, never the route template.
     * @param string $clientKey The key sent by the client.
     * @throws JsonException
     */
    public function __construct(
        public Scope $scope,
        public string $method,
        public string $host,
        public string $path,
        public string $clientKey,
    ) {
        $this->hash = hash('sha256', json_encode(
            [$scope->type, $scope->id, $method, $host, $path, $clientKey],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }
}
