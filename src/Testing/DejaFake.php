<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\KeyRecord;
use Vherbaut\Deja\Data\Problem;
use Vherbaut\Deja\DejaManager;
use Vherbaut\Deja\Events\FingerprintMismatch;
use Vherbaut\Deja\Events\KeyInProgress;
use Vherbaut\Deja\Events\ResponseReplayed;
use Vherbaut\Deja\Events\ResponseStored;
use Vherbaut\Deja\Stores\InMemoryStore;

/** Replaces the store with an in-memory one and records replays, stored responses and conflicts (409 and 422) for assertions. */
final class DejaFake
{
    /** @var array<string, list<KeyRecord>> */
    private array $recorded = [
        ResponseReplayed::class => [],
        ResponseStored::class => [],
        KeyInProgress::class => [],
        FingerprintMismatch::class => [],
    ];

    /**
     * Create the fake and start recording.
     *
     * @param DejaManager $manager The real manager, which keeps serving the facade.
     * @param InMemoryStore $store The in-memory store bound in place of the configured one.
     * @param Dispatcher $events The event dispatcher to record from.
     */
    public function __construct(
        private readonly DejaManager $manager,
        private readonly InMemoryStore $store,
        Dispatcher $events,
    ) {
        foreach (array_keys($this->recorded) as $event) {
            $events->listen($event, function (ResponseReplayed|ResponseStored|KeyInProgress|FingerprintMismatch $fired): void {
                $this->recorded[$fired::class][] = $fired->record;
            });
        }
    }

    /**
     * Assert that a response of the path was replayed, a given number of times when $times is set.
     *
     * @param string $path The request path, such as "/orders".
     * @param int|null $times The exact number of replays, or null for at least one.
     *
     * @return void
     */
    public function assertReplayed(string $path, ?int $times = null): void
    {
        $this->assertCount(ResponseReplayed::class, $path, $times, 'replayed');
    }

    /**
     * Assert that a response of the path was stored for replay, a given number of times when $times is set.
     *
     * @param string $path The request path.
     * @param int|null $times The exact number of stored responses, or null for at least one.
     *
     * @return void
     */
    public function assertStored(string $path, ?int $times = null): void
    {
        $this->assertCount(ResponseStored::class, $path, $times, 'stored');
    }

    /**
     * Assert that no response of the path was stored.
     *
     * @param string $path The request path.
     *
     * @return void
     */
    public function assertNotStored(string $path): void
    {
        $this->assertCount(ResponseStored::class, $path, 0, 'stored');
    }

    /**
     * Assert that a request of the path was refused: 409 while its key was in progress, or 422 for a key reused with another request.
     *
     * @param string $path The request path.
     * @param int|null $times The exact number of conflicts, or null for at least one.
     *
     * @return void
     */
    public function assertConflict(string $path, ?int $times = null): void
    {
        $this->assertCount([KeyInProgress::class, FingerprintMismatch::class], $path, $times, 'answered with a conflict');
    }

    /**
     * Run a block of code once per key through the real manager, on the in-memory store.
     *
     * @param string $key The key.
     * @param Closure(): mixed $callback The work to run once.
     * @param int|null $ttl Seconds the value is replayed.
     * @param int|null $lease Seconds the key is held while the callback runs.
     * @return mixed The value of the callback.
     */
    public function once(string $key, Closure $callback, ?int $ttl = null, ?int $lease = null): mixed
    {
        return $this->manager->once($key, $callback, $ttl, $lease);
    }

    /**
     * Register a named scope on the real manager.
     *
     * @param string $name The scope name.
     * @param class-string<ScopeResolver>|Closure(Request): mixed $resolver A resolver class or a closure.
     *
     * @return void
     */
    public function scope(string $name, string|Closure $resolver): void
    {
        $this->manager->scope($name, $resolver);
    }

    /**
     * Replace the error renderer on the real manager.
     *
     * @param (Closure(Problem, Request): Response)|null $renderer The renderer, or null for the default one.
     *
     * @return void
     */
    public function renderErrorsUsing(?Closure $renderer): void
    {
        $this->manager->renderErrorsUsing($renderer);
    }

    /**
     * Render a problem through the real manager.
     *
     * @param Problem $problem The problem.
     * @param Request $request The request.
     * @return Response The error response.
     */
    public function renderProblem(Problem $problem, Request $request): Response
    {
        return $this->manager->renderProblem($problem, $request);
    }

    /**
     * Build the hidden key field of the @deja directive.
     *
     * @return HtmlString The field.
     */
    public function field(): HtmlString
    {
        return $this->manager->field();
    }

    /**
     * Add a store driver on the real manager; the fake keeps its in-memory store.
     *
     * @param string $driver The driver name.
     * @param Closure(ContainerContract): IdempotencyStore $factory Builds the store.
     *
     * @return void
     */
    public function extend(string $driver, Closure $factory): void
    {
        $this->manager->extend($driver, $factory);
        Container::getInstance()->instance(IdempotencyStore::class, $this->store);
    }

    /**
     * Return the in-memory store.
     *
     * @return InMemoryStore The store.
     */
    public function store(): InMemoryStore
    {
        return $this->store;
    }

    /**
     * Count the recorded events of a path and compare.
     *
     * @param class-string|list<class-string> $events The recorded events to count.
     * @param string $path The request path.
     * @param int|null $times The exact count, or null for at least one.
     * @param string $verb How the outcome reads in failure messages.
     *
     * @return void
     */
    private function assertCount(string|array $events, string $path, ?int $times, string $verb): void
    {
        $path = '/'.ltrim($path, '/');
        $records = array_merge(...array_map(fn (string $event): array => $this->recorded[$event] ?? [], (array) $events));
        $count = count(array_filter($records, static fn (KeyRecord $record): bool => $record->path === $path));

        if ($times === null) {
            Assert::assertGreaterThan(0, $count, "Expected [{$path}] to be {$verb}, but it was not.");

            return;
        }

        Assert::assertSame($times, $count, sprintf(
            'Expected [%s] to be %s %d %s, but it was %s %d %s.',
            $path,
            $verb,
            $times,
            $times === 1 ? 'time' : 'times',
            $verb,
            $count,
            $count === 1 ? 'time' : 'times',
        ));
    }
}
