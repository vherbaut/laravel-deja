<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Http;

use Illuminate\Http\JsonResponse;
use Vherbaut\Deja\Attributes\Idempotent;

/** A controller protected as a whole by the Idempotent attribute on its class. */
#[Idempotent(scope: 'ip')]
final class IdempotentController
{
    public static int $runs = 0;

    /**
     * Create a refund once per key.
     *
     * @return JsonResponse The created refund.
     */
    public function store(): JsonResponse
    {
        self::$runs++;

        return new JsonResponse(['run' => self::$runs], 201);
    }

    /**
     * Read the refunds; GET requests are never protected.
     *
     * @return JsonResponse The refunds.
     */
    public function index(): JsonResponse
    {
        self::$runs++;

        return new JsonResponse(['run' => self::$runs]);
    }
}
