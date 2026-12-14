<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\Request;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Contracts\Fingerprinter;
use Vherbaut\Deja\Contracts\KeyResolver;
use Vherbaut\Deja\Contracts\ResponsePolicy;
use Vherbaut\Deja\Coordinator\Busy;
use Vherbaut\Deja\Coordinator\Coordinator;
use Vherbaut\Deja\Coordinator\Decision;
use Vherbaut\Deja\Coordinator\Executed;
use Vherbaut\Deja\Coordinator\Mismatched;
use Vherbaut\Deja\Coordinator\Outcome;
use Vherbaut\Deja\Coordinator\Replayed;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Problem;
use Vherbaut\Deja\Data\RouteOptions;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\DejaManager;
use Vherbaut\Deja\Enums\KeyFormat;
use Vherbaut\Deja\Enums\ProblemType;
use Vherbaut\Deja\Enums\ReleaseReason;
use Vherbaut\Deja\Enums\UnstorableStrategy;
use Vherbaut\Deja\Exceptions\InvalidRouteOptions;
use Vherbaut\Deja\Exceptions\UnstorableResponse;
use Vherbaut\Deja\Fingerprinting\FieldFilter;
use Vherbaut\Deja\Http\BrowserRequest;
use Vherbaut\Deja\Http\ResponseSerializer;
use Vherbaut\Deja\Http\SessionFlash;
use Vherbaut\Deja\Keys\KeyValidator;
use Vherbaut\Deja\Scopes\ScopeRegistry;
use Vherbaut\Deja\Support\DejaConfig;

/** Makes a route idempotent: an HTTP adapter around the Coordinator. */
final readonly class Idempotent
{
    private const FIRST_POLL_MICROSECONDS = 100_000;

    private const MAX_POLL_MICROSECONDS = 1_000_000;

    /**
     * Create the middleware.
     *
     * @param Container $container The container, used for per-route implementations.
     * @param DejaConfig $config The package configuration.
     * @param Coordinator $coordinator The coordinator.
     * @param ScopeRegistry $scopes The scope registry.
     * @param KeyValidator $validator The key validator.
     * @param ResponseSerializer $serializer The response serializer.
     * @param SessionFlash $flash Captures and restores session flash data.
     * @param DejaManager $deja The manager, used to render errors.
     * @param Translator $translator The translator, used for the parts of error details built here.
     */
    public function __construct(
        private Container $container,
        private DejaConfig $config,
        private Coordinator $coordinator,
        private ScopeRegistry $scopes,
        private KeyValidator $validator,
        private ResponseSerializer $serializer,
        private SessionFlash $flash,
        private DejaManager $deja,
        private Translator $translator,
    ) {}

    /**
     * Build the middleware string for a route; options are encoded so they survive route:cache.
     *
     * @param bool|null $required Whether a missing key is rejected with 400.
     * @param int|null $ttl Seconds a completed response is replayed.
     * @param int|null $lease Seconds a claim is held.
     * @param string|null $scope A registered scope name or a ScopeResolver class name.
     * @param string|null $format The required key format: "any" or "uuid".
     * @param list<int|string> $store Statuses to store on this route, such as [409] or ["5xx"].
     * @param list<int|string> $dontStore Statuses never to store on this route.
     * @param class-string<KeyResolver>|null $keyResolver A KeyResolver class for this route.
     * @param class-string<Fingerprinter>|null $fingerprinter A Fingerprinter class for this route.
     * @param class-string<ResponsePolicy>|null $responsePolicy A ResponsePolicy class for this route.
     * @param FieldFilter|null $fingerprint new Only([...]) or new Except([...]) to choose the fingerprinted fields.
     * @param list<string> $withHeaders Request headers added to the fingerprint.
     * @param string|null $keyHeader The header carrying the key, instead of the configured header and input.
     * @param string|null $keyInput The input field carrying the key, instead of the configured header and input.
     * @return string The middleware definition.
     *
     * @throws InvalidRouteOptions When an option is invalid.
     */
    public static function using(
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
    ): string {
        $encoded = (new RouteOptions(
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
        ))->encode();

        return $encoded === '' ? self::class : self::class.':'.$encoded;
    }

    /**
     * Build the middleware string for a webhook route: the key is the provider's event id, required, in the global scope.
     *
     * @param string|null $header The header carrying the event id, such as "X-GitHub-Delivery".
     * @param string|null $input The body field carrying the event id, in dot notation, such as "id".
     * @param int|null $ttl Seconds a delivery is remembered; cover the provider's retry window.
     * @param int|null $lease Seconds a claim is held.
     * @param list<int|string> $store Statuses to store on this route.
     * @param list<int|string> $dontStore Statuses never to store on this route.
     * @param FieldFilter|null $fingerprint new Only([...]) or new Except([...]) to choose the fingerprinted fields.
     * @return string The middleware definition.
     *
     * @throws InvalidRouteOptions When neither a header nor a field is given, or an option is invalid.
     */
    public static function webhook(
        ?string $header = null,
        ?string $input = null,
        ?int $ttl = null,
        ?int $lease = null,
        array $store = [],
        array $dontStore = [],
        ?FieldFilter $fingerprint = null,
    ): string {
        if ($header === null && $input === null) {
            throw InvalidRouteOptions::because('webhook needs a header or an input field to read the event id from.');
        }

        return self::using(
            required: true,
            ttl: $ttl,
            lease: $lease,
            scope: 'global',
            store: $store,
            dontStore: $dontStore,
            fingerprint: $fingerprint,
            keyHeader: $header,
            keyInput: $input,
        );
    }

    /**
     * Run the request at most once per key, replay it, or answer with a problem.
     *
     * @param Request $request The incoming request.
     * @param Closure(Request): Response $next The rest of the pipeline.
     * @param string|null $options The encoded route options.
     * @return Response The response.
     */
    public function handle(Request $request, Closure $next, ?string $options = null): Response
    {
        if (! in_array($request->getMethod(), $this->config->methods(), true)) {
            return $next($request);
        }

        $routeOptions = RouteOptions::decode($options);
        $clientKey = $this->keyResolver($routeOptions)->resolve($request, $routeOptions);

        if ($clientKey === null) {
            return ($routeOptions->required ?? $this->config->required())
                ? $this->problem($this->missingKey($routeOptions, $request), $request)
                : $next($request);
        }

        if (! $this->validator->isValid($clientKey, $routeOptions)) {
            return $this->problem($this->invalidKey($routeOptions), $request);
        }

        $key = new IdempotencyKey(
            scope: $this->scopes->resolver($routeOptions->scope ?? $this->config->scope())->resolve($request),
            method: $request->getMethod(),
            host: strtolower($request->getHost()),
            path: $request->getPathInfo(),
            clientKey: $clientKey,
        );
        $policy = $this->responsePolicy($routeOptions);

        $fingerprint = $this->fingerprinter($routeOptions)->fingerprint($request, $routeOptions);
        $run = fn (bool $announceBusy): Outcome => $this->coordinator->run(
            key: $key,
            fingerprint: $fingerprint,
            leaseSeconds: $routeOptions->lease ?? $this->config->lease(),
            ttl: $routeOptions->ttl ?? $this->config->ttl(),
            callback: fn (): Response => $next($request),
            decide: fn (Response $response): Decision => $this->decide($request, $response, $policy, $routeOptions),
            announceBusy: $announceBusy,
        );

        $outcome = $run(true);

        $budget = $this->browserWaitMicroseconds($request);
        $delay = self::FIRST_POLL_MICROSECONDS;

        while ($outcome instanceof Busy && $budget > 0) {
            $pause = min($delay, $budget);
            Sleep::usleep($pause);
            $budget -= $pause;
            $delay = min($delay * 2, self::MAX_POLL_MICROSECONDS);
            $outcome = $run(false);
        }

        return match (true) {
            $outcome instanceof Executed && $outcome->value instanceof Response => $outcome->value,
            $outcome instanceof Replayed => $this->replay($request, $outcome),
            $outcome instanceof Busy => $this->problem(new Problem(
                ProblemType::KeyInProgress,
                headers: ['Retry-After' => (string) $outcome->retryAfter],
                replacements: ['seconds' => $outcome->retryAfter],
            ), $request),
            $outcome instanceof Mismatched => $this->problem(new Problem(ProblemType::FingerprintMismatch), $request),
            default => throw new LogicException('Unexpected idempotency outcome ['.$outcome::class.'].'),
        };
    }

    /**
     * Return how long a request waits for a key in progress: only browsers wait, so a double click gets the first response.
     *
     * The wait holds a PHP worker, so it is off unless browser_wait is set.
     *
     * @param Request $request The request.
     * @return int The wait in microseconds, zero for API clients or when browser_wait is null.
     */
    private function browserWaitMicroseconds(Request $request): int
    {
        $wait = $this->config->browserWait();

        if ($wait === null || ! BrowserRequest::matches($request)) {
            return 0;
        }

        return $wait * 1_000_000;
    }

    /**
     * Tell whether Laravel rendered the response from a ValidationException, as a failed form or JSON validation.
     *
     * A redirect that flashes errors by hand is not one: the route may have had side effects, so it is stored.
     *
     * @param Response $response The response produced by the route.
     * @return bool True when the response carries a ValidationException.
     */
    private function failedValidation(Response $response): bool
    {
        return property_exists($response, 'exception') && $response->exception instanceof ValidationException;
    }

    /**
     * Decide whether the response is stored or its key released.
     *
     * @param Request $request The request that just ran.
     * @param Response $response The response produced by the route.
     * @param ResponsePolicy $policy The response policy of the route.
     * @param RouteOptions $options The route options.
     * @return Decision The decision.
     */
    private function decide(Request $request, Response $response, ResponsePolicy $policy, RouteOptions $options): Decision
    {
        if ($this->failedValidation($response)) {
            return Decision::release(ReleaseReason::Validation);
        }

        if (! $policy->shouldStore($response, $options)) {
            return Decision::release(ReleaseReason::Status);
        }

        $flash = $this->config->replayFlash() ? $this->flash->capture($request) : [];
        $stored = $this->serializer->toStoredResult($response, $flash);

        if (! $stored instanceof StoredResult) {
            return Decision::notStorable(
                $stored,
                $this->config->unstorable() === UnstorableStrategy::Reject ? UnstorableResponse::of($response::class) : null,
            );
        }

        return Decision::store($stored);
    }

    /**
     * Rebuild the stored response and flash its session data again.
     *
     * @param Request $request The replayed request.
     * @param Replayed $outcome The replay outcome.
     * @return \Illuminate\Http\Response The replayed response.
     */
    private function replay(Request $request, Replayed $outcome): \Illuminate\Http\Response
    {
        $this->flash->restore($request, $outcome->result->flash);

        return $this->serializer->toResponse($outcome->result);
    }

    /**
     * Build the missing key problem, naming where the route expects the key.
     *
     * A browser form on a route reading the default key sources is told to add the @deja directive.
     *
     * @param RouteOptions $options The route options.
     * @param Request $request The request without a key.
     * @return Problem The problem.
     */
    private function missingKey(RouteOptions $options, Request $request): Problem
    {
        if ($options->keyHeader === null && $options->keyInput === null && BrowserRequest::matches($request)) {
            return new Problem(ProblemType::MissingKey, detail: 'detail_form');
        }

        if ($options->keyHeader === null && $options->keyInput !== null) {
            return new Problem(ProblemType::MissingKey, replacements: ['field' => $options->keyInput], detail: 'detail_field');
        }

        return new Problem(ProblemType::MissingKey, replacements: ['header' => $options->keyHeader ?? $this->config->header()]);
    }

    /**
     * Build the invalid key problem with the rules of the route.
     *
     * @param RouteOptions $options The route options.
     * @return Problem The problem.
     */
    private function invalidKey(RouteOptions $options): Problem
    {
        $format = $options->keyFormat() ?? $this->config->format();

        return new Problem(ProblemType::InvalidKey, replacements: [
            'max' => $this->config->maxLength(),
            'format' => $format === KeyFormat::Uuid ? $this->uuidRule() : '',
        ]);
    }

    /**
     * Translate the UUID part of the invalid key detail.
     *
     * @return string The translated fragment.
     */
    private function uuidRule(): string
    {
        $line = $this->translator->get('deja::errors.invalid_key.uuid');

        return is_string($line) ? $line : '';
    }

    /**
     * Render a problem through the manager.
     *
     * @param Problem $problem The problem.
     * @param Request $request The request.
     * @return Response The error response.
     */
    private function problem(Problem $problem, Request $request): Response
    {
        return $this->deja->renderProblem($problem, $request);
    }

    /**
     * Resolve the key resolver of the route.
     *
     * @param RouteOptions $options The route options.
     * @return KeyResolver The resolver.
     */
    private function keyResolver(RouteOptions $options): KeyResolver
    {
        $resolver = $this->container->make($options->keyResolver ?? KeyResolver::class);

        return $resolver instanceof KeyResolver
            ? $resolver
            : throw InvalidRouteOptions::because('keyResolver must implement '.KeyResolver::class.'.');
    }

    /**
     * Resolve the fingerprinter of the route.
     *
     * @param RouteOptions $options The route options.
     * @return Fingerprinter The fingerprinter.
     */
    private function fingerprinter(RouteOptions $options): Fingerprinter
    {
        $fingerprinter = $this->container->make($options->fingerprinter ?? Fingerprinter::class);

        return $fingerprinter instanceof Fingerprinter
            ? $fingerprinter
            : throw InvalidRouteOptions::because('fingerprinter must implement '.Fingerprinter::class.'.');
    }

    /**
     * Resolve the response policy of the route.
     *
     * @param RouteOptions $options The route options.
     * @return ResponsePolicy The policy.
     */
    private function responsePolicy(RouteOptions $options): ResponsePolicy
    {
        $policy = $this->container->make($options->responsePolicy ?? ResponsePolicy::class);

        return $policy instanceof ResponsePolicy
            ? $policy
            : throw InvalidRouteOptions::because('responsePolicy must implement '.ResponsePolicy::class.'.');
    }
}
