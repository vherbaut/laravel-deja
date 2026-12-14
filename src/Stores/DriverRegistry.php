<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

use Closure;
use Illuminate\Contracts\Container\Container;

/** Holds the store drivers added with Deja::extend(), by name. */
final class DriverRegistry
{
    /** @var array<string, Closure(Container): mixed> */
    private array $drivers = [];

    /**
     * Add a driver.
     *
     * @param string $name The driver name, used as deja.store.
     * @param Closure(Container): mixed $factory Builds the store; it must return an IdempotencyStore.
     *
     * @return void
     */
    public function extend(string $name, Closure $factory): void
    {
        $this->drivers[$name] = $factory;
    }

    /**
     * Find the factory of a driver.
     *
     * @param string $name The driver name.
     * @return (Closure(Container): mixed)|null The factory, or null when the driver was not added.
     */
    public function factory(string $name): ?Closure
    {
        return $this->drivers[$name] ?? null;
    }
}
