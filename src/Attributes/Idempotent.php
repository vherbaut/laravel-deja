<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Attributes;

use Attribute;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Vherbaut\Deja\Contracts\Fingerprinter;
use Vherbaut\Deja\Contracts\KeyResolver;
use Vherbaut\Deja\Contracts\ResponsePolicy;
use Vherbaut\Deja\Fingerprinting\FieldFilter;
use Vherbaut\Deja\Http\Middleware\Idempotent as IdempotentMiddleware;

/**
 * Makes a controller or an action idempotent through Laravel 13 controller middleware attributes.
 *
 * Laravel 11 and 12 have no such attributes: use HasMiddleware or Idempotent::using() on the route instead.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class Idempotent extends Middleware
{
    /**
     * Create the attribute with the same options as Idempotent::using().
     *
     * @param bool|null $required Whether a missing key is rejected with 400.
     * @param int|null $ttl Seconds a completed response is replayed.
     * @param int|null $lease Seconds a claim is held.
     * @param string|null $scope A registered scope name or a ScopeResolver class name.
     * @param string|null $format The required key format: "any" or "uuid".
     * @param list<int|string> $store Statuses to store, such as [409] or ["5xx"].
     * @param list<int|string> $dontStore Statuses never to store.
     * @param class-string<KeyResolver>|null $keyResolver A KeyResolver class.
     * @param class-string<Fingerprinter>|null $fingerprinter A Fingerprinter class.
     * @param class-string<ResponsePolicy>|null $responsePolicy A ResponsePolicy class.
     * @param FieldFilter|null $fingerprint new Only([...]) or new Except([...]) to choose the fingerprinted fields.
     * @param list<string> $withHeaders Request headers added to the fingerprint.
     * @param string|null $keyHeader The header carrying the key, instead of the configured header and input.
     * @param string|null $keyInput The input field carrying the key, instead of the configured header and input.
     * @param list<string>|null $only On a controller, the only actions to protect.
     * @param list<string>|null $except On a controller, the actions to leave alone.
     */
    public function __construct(
        ?bool $required = null,
        ?int $ttl = null,
        ?int $lease = null,
        ?string $scope = null,
        ?string $format = null,
        array $store = [],
        array $dontStore = [],
        ?string $keyResolver = null,
        ?string $fingerprinter = null,
        ?string $responsePolicy = null,
        ?FieldFilter $fingerprint = null,
        array $withHeaders = [],
        ?string $keyHeader = null,
        ?string $keyInput = null,
        ?array $only = null,
        ?array $except = null,
    ) {
        parent::__construct(
            IdempotentMiddleware::using(
                required: $required,
                ttl: $ttl,
                lease: $lease,
                scope: $scope,
                format: $format,
                store: $store,
                dontStore: $dontStore,
                keyResolver: $keyResolver,
                fingerprinter: $fingerprinter,
                responsePolicy: $responsePolicy,
                fingerprint: $fingerprint,
                withHeaders: $withHeaders,
                keyHeader: $keyHeader,
                keyInput: $keyInput,
            ),
            $only,
            $except,
        );
    }
}
