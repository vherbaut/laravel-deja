<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Facades;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\DejaManager;
use Vherbaut\Deja\Stores\InMemoryStore;
use Vherbaut\Deja\Testing\DejaFake;

/**
 * Static access to the laravel-deja manager.
 *
 * @method static mixed once(string $key, \Closure $callback, int|null $ttl = null, int|null $lease = null)
 * @method static void scope(string $name, string|\Closure $resolver)
 * @method static void renderErrorsUsing(\Closure|null $renderer)
 * @method static \Symfony\Component\HttpFoundation\Response renderProblem(\Vherbaut\Deja\Data\Problem $problem, \Illuminate\Http\Request $request)
 * @method static \Illuminate\Support\HtmlString field()
 * @method static void extend(string $driver, \Closure $factory)
 * @method static \Vherbaut\Deja\Contracts\IdempotencyStore store()
 * @method static void assertReplayed(string $path, int|null $times = null)
 * @method static void assertStored(string $path, int|null $times = null)
 * @method static void assertNotStored(string $path)
 * @method static void assertConflict(string $path, int|null $times = null)
 *
 * @see DejaManager
 * @see DejaFake
 */
final class Deja extends Facade
{
    /**
     * Keep keys in memory and record replays, stored responses and conflicts for assertions.
     *
     * @return DejaFake The fake, also serving the facade from now on.
     */
    public static function fake(): DejaFake
    {
        $app = Container::getInstance();
        $store = new InMemoryStore;
        $app->instance(IdempotencyStore::class, $store);

        $fake = new DejaFake($app->make(DejaManager::class), $store, $app->make(Dispatcher::class));

        // Only the facade is swapped: the middleware keeps resolving the real manager from the container.
        self::$resolvedInstance[DejaManager::class] = $fake;

        return $fake;
    }

    /**
     * Return the container binding behind the facade.
     *
     * @return string The manager class.
     */
    protected static function getFacadeAccessor(): string
    {
        return DejaManager::class;
    }
}
