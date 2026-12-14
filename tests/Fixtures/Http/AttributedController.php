<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Http;

use Illuminate\Http\JsonResponse;
use Vherbaut\Deja\Attributes\Idempotent;
use Vherbaut\Deja\Fingerprinting\Except;

/** A controller protected by the Idempotent attribute on one action. */
final class AttributedController
{
    public static int $runs = 0;

    /**
     * Create an invoice once per key.
     *
     * @return JsonResponse The created invoice.
     */
    #[Idempotent(ttl: 60, dontStore: [409])]
    public function store(): JsonResponse
    {
        self::$runs++;

        return new JsonResponse(['run' => self::$runs], 201);
    }

    /**
     * Create a payment once per key, whatever its client timestamp.
     *
     * @return JsonResponse The created payment.
     */
    #[Idempotent(fingerprint: new Except(['client_ts']))]
    public function pay(): JsonResponse
    {
        self::$runs++;

        return new JsonResponse(['run' => self::$runs], 201);
    }

    /**
     * An unprotected action of the same controller.
     *
     * @return JsonResponse The response.
     */
    public function preview(): JsonResponse
    {
        self::$runs++;

        return new JsonResponse(['run' => self::$runs], 201);
    }
}
