<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use Vherbaut\Deja\DejaServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * Load the package service provider.
     *
     * @param Application $app The test application.
     * @return list<class-string> The providers to register.
     */
    protected function getPackageProviders($app): array
    {
        return [DejaServiceProvider::class];
    }

    /**
     * Run the package migration against the test database.
     *
     * @return void
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /**
     * Use an in-memory SQLite database by default.
     *
     * @param Application $app The test application.
     * @return void
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
    }
}
