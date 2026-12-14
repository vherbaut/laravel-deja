<?php

declare(strict_types=1);

namespace Vherbaut\Deja;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Contracts\ProblemRenderer;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Problem;
use Vherbaut\Deja\Once\OnceInProgress;
use Vherbaut\Deja\Once\OnceRunner;
use Vherbaut\Deja\Once\UnreplayableValue;
use Vherbaut\Deja\Scopes\ScopeRegistry;
use Vherbaut\Deja\Stores\DriverRegistry;
use Vherbaut\Deja\Support\DejaConfig;

/** The root of the Deja facade: once(), scope registration, store drivers, error rendering, the Blade field and the store. */
final class DejaManager
{
    /** @var (Closure(Problem, Request): Response)|null */
    private ?Closure $problemRenderer = null;

    /**
     * Create the manager.
     *
     * @param Container $container The container.
     * @param ScopeRegistry $scopes The scope registry.
     * @param DejaConfig $config The package configuration.
     */
    public function __construct(
        private readonly Container $container,
        private readonly ScopeRegistry $scopes,
        private readonly DejaConfig $config,
    ) {}

    /**
     * Register a named scope, usable as Idempotent::using(scope: $name) even after route:cache.
     *
     * @param string $name The scope name.
     * @param class-string<ScopeResolver>|Closure(Request): mixed $resolver A resolver class, or a closure returning a string, an int or a Scope.
     * @return void
     */
    public function scope(string $name, string|Closure $resolver): void
    {
        $this->scopes->register($name, $resolver);
    }

    /**
     * Replace the error renderer, or restore the default one with null.
     *
     * @param (Closure(Problem, Request): Response)|null $renderer The renderer.
     * @return void
     */
    public function renderErrorsUsing(?Closure $renderer): void
    {
        $this->problemRenderer = $renderer;
    }

    /**
     * Render a laravel-deja error.
     *
     * @param Problem $problem The error.
     * @param Request $request The request that caused it.
     * @return Response The error response.
     */
    public function renderProblem(Problem $problem, Request $request): Response
    {
        if ($this->problemRenderer instanceof Closure) {
            return ($this->problemRenderer)($problem, $request);
        }

        $renderer = $this->container->make(ProblemRenderer::class);

        return $renderer->render($problem, $request);
    }

    /**
     * Build the hidden form field rendered by @deja, holding a fresh key.
     *
     * @return HtmlString The hidden input.
     */
    public function field(): HtmlString
    {
        return new HtmlString(sprintf(
            '<input type="hidden" name="%s" value="%s">',
            htmlspecialchars($this->config->input(), ENT_QUOTES),
            Str::uuid()->toString(),
        ));
    }

    /**
     * Run a block of code at most once per key and return its value, replayed on later calls.
     *
     * @param string $key The key, such as "invoice:42:send".
     * @param Closure(): mixed $callback The work to run once; it must return null, a scalar or an array.
     * @param int|null $ttl Seconds the value is replayed, the configured ttl when null.
     * @param int|null $lease Seconds the key is held while the callback runs, the configured lease when null.
     * @return mixed The value of the callback, now or from its first run.
     *
     * @throws OnceInProgress When the key is running elsewhere.
     * @throws UnreplayableValue When the callback returned something JSON cannot hold.
     */
    public function once(string $key, Closure $callback, ?int $ttl = null, ?int $lease = null): mixed
    {
        return $this->container->make(OnceRunner::class)->run($key, $callback, $ttl, $lease);
    }

    /**
     * Add a store driver, selected by setting deja.store to its name.
     *
     * @param string $driver The driver name.
     * @param Closure(Container): IdempotencyStore $factory Builds the store from the container.
     *
     * @return void
     */
    public function extend(string $driver, Closure $factory): void
    {
        $this->container->make(DriverRegistry::class)->extend($driver, $factory);
        $this->container->forgetInstance(IdempotencyStore::class);
    }

    /**
     * Return the configured store.
     *
     * @return IdempotencyStore The store.
     */
    public function store(): IdempotencyStore
    {
        return $this->container->make(IdempotencyStore::class);
    }
}
