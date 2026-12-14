<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use Vherbaut\Deja\Enums\KeyState;

/** Metadata about a stored key, without the response body; carried by events and listings. */
final readonly class KeyRecord
{
    /**
     * Create a key record.
     *
     * @param string $hash The sha256 storage hash.
     * @param string $scopeType The scope type.
     * @param string|null $scopeId The scope identifier.
     * @param string $clientKey The key sent by the client.
     * @param string $method The request method.
     * @param string $host The request host.
     * @param string $path The real request path.
     * @param string $fingerprint The fingerprint recorded at claim time.
     * @param KeyState $state The current state.
     * @param int|null $status The stored status code, once completed.
     * @param int|null $lockedUntil The lease end as a Unix timestamp, while processing.
     * @param int $expiresAt The Unix timestamp after which the record is dead.
     * @param int $createdAt The Unix timestamp of the claim.
     */
    public function __construct(
        public string $hash,
        public string $scopeType,
        public ?string $scopeId,
        public string $clientKey,
        public string $method,
        public string $host,
        public string $path,
        public string $fingerprint,
        public KeyState $state,
        public ?int $status,
        public ?int $lockedUntil,
        public int $expiresAt,
        public int $createdAt,
    ) {}

    /**
     * Build the record of a fresh claim; a processing record expires when its lease ends.
     *
     * @param IdempotencyKey $key The claimed key.
     * @param string $fingerprint The request fingerprint.
     * @param int $now The current Unix timestamp.
     * @param int $leaseSeconds The lease duration.
     * @return self The processing record.
     */
    public static function processing(IdempotencyKey $key, string $fingerprint, int $now, int $leaseSeconds): self
    {
        return new self(
            hash: $key->hash,
            scopeType: $key->scope->type,
            scopeId: $key->scope->id,
            clientKey: $key->clientKey,
            method: $key->method,
            host: $key->host,
            path: $key->path,
            fingerprint: $fingerprint,
            state: KeyState::Processing,
            status: null,
            lockedUntil: $now + $leaseSeconds,
            expiresAt: $now + $leaseSeconds,
            createdAt: $now,
        );
    }

    /**
     * Return a copy moved to the completed state.
     *
     * @param int $status The stored status code.
     * @param int $expiresAt The Unix timestamp at which the stored result expires.
     * @return self The completed record.
     */
    public function completed(int $status, int $expiresAt): self
    {
        return new self(
            hash: $this->hash,
            scopeType: $this->scopeType,
            scopeId: $this->scopeId,
            clientKey: $this->clientKey,
            method: $this->method,
            host: $this->host,
            path: $this->path,
            fingerprint: $this->fingerprint,
            state: KeyState::Completed,
            status: $status,
            lockedUntil: null,
            expiresAt: $expiresAt,
            createdAt: $this->createdAt,
        );
    }

    /**
     * Return a copy whose lease, and therefore expiry, ends at the given time.
     *
     * @param int $lockedUntil The new lease end as a Unix timestamp.
     * @return self The extended record.
     */
    public function withLease(int $lockedUntil): self
    {
        return new self(
            hash: $this->hash,
            scopeType: $this->scopeType,
            scopeId: $this->scopeId,
            clientKey: $this->clientKey,
            method: $this->method,
            host: $this->host,
            path: $this->path,
            fingerprint: $this->fingerprint,
            state: $this->state,
            status: $this->status,
            lockedUntil: $lockedUntil,
            expiresAt: $lockedUntil,
            createdAt: $this->createdAt,
        );
    }

    /**
     * Tell whether the record still holds the key at the given time.
     *
     * @param int $now The current Unix timestamp.
     * @return bool True while the lease is valid or the stored result has not expired.
     */
    public function isLive(int $now): bool
    {
        return $this->expiresAt > $now;
    }
}
