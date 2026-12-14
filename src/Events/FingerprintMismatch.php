<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Events;

use Vherbaut\Deja\Data\KeyRecord;

/** Dispatched when a key comes back with a different request; the request is answered with 422. */
final readonly class FingerprintMismatch
{
    /**
     * Create the event.
     *
     * @param KeyRecord $record The stored key, with the fingerprint recorded at claim time.
     * @param string $fingerprint The fingerprint of the rejected request.
     */
    public function __construct(
        public KeyRecord $record,
        public string $fingerprint,
    ) {}
}
