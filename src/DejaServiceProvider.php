<?php

declare(strict_types=1);

namespace Vherbaut\Deja;

use Illuminate\Support\ServiceProvider;

/** Registers laravel-deja bindings, configuration, migration, middleware alias and Blade directive. */
final class DejaServiceProvider extends ServiceProvider
{
    /**
     * Register the package bindings.
     *
     * @return void
     */
    public function register(): void {}
}
