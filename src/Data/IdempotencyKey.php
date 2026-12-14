<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

/** A client key bound to its scope and to the real request target, with its storage hash. */
final readonly class IdempotencyKey
{
    public string $hash;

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
