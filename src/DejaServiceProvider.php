<?php

declare(strict_types=1);

namespace Vherbaut\Deja;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Vherbaut\Deja\Console\ForgetCommand;
use Vherbaut\Deja\Console\ListCommand;
use Vherbaut\Deja\Console\PruneCommand;
use Vherbaut\Deja\Contracts\Fingerprinter;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Contracts\KeyResolver;
use Vherbaut\Deja\Contracts\ProblemRenderer;
use Vherbaut\Deja\Contracts\ResponsePolicy;
use Vherbaut\Deja\Exceptions\InvalidConfiguration;
use Vherbaut\Deja\Http\Middleware\Idempotent;
use Vherbaut\Deja\Scopes\ScopeRegistry;
use Vherbaut\Deja\Stores\DriverRegistry;
use Vherbaut\Deja\Stores\StoreFactory;
use Vherbaut\Deja\Support\DejaConfig;
use Vherbaut\Deja\Support\Uuid7;

/** Registers laravel-deja bindings, configuration, migrations, translations, commands, middleware alias and Blade directive. */
final class DejaServiceProvider extends ServiceProvider
{
    /**
     * Register the package bindings; the store is only built when first used.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/deja.php', 'deja');

        $this->app->singleton(DejaConfig::class);
        $this->app->singleton(ScopeRegistry::class);
        $this->app->singleton(DejaManager::class);
        $this->app->singleton(DriverRegistry::class);
        $this->app->singleton(
            IdempotencyStore::class,
            static fn (Container $app): IdempotencyStore => $app->make(StoreFactory::class)->make(),
        );

        $this->bindImplementation(KeyResolver::class, 'key_resolver');
        $this->bindImplementation(Fingerprinter::class, 'fingerprinter');
        $this->bindImplementation(ResponsePolicy::class, 'response_policy');
        $this->bindImplementation(ProblemRenderer::class, 'problem_renderer');
    }

    /**
     * Publish the package files and register the middleware alias and the @deja directive.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'deja');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/deja.php' => $this->app->configPath('deja.php')], 'deja-config');
            $this->publishesMigrations($this->migrations(), 'deja-migrations');
            $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/deja')], 'deja-translations');
            $this->commands([ListCommand::class, ForgetCommand::class, PruneCommand::class]);
        }

        $this->app->make(Router::class)->aliasMiddleware('deja', Idempotent::class);

        $app = $this->app;

        PendingRequest::macro('idempotent', function (?string $key = null, ?string $header = null) use ($app): PendingRequest {
            $header ??= $app->make(DejaConfig::class)->header();

            return $this->withHeaders([$header => $key ?? Uuid7::generate()]);
        });

        $this->callAfterResolving(BladeCompiler::class, static function (BladeCompiler $blade): void {
            $blade->directive('deja', static fn (): string => '<?php echo \\'.Facades\Deja::class.'::field(); ?>');
        });
    }

    /**
     * Bind a contract to the class named in the configuration.
     *
     * @param class-string $contract The contract.
     * @param string $configKey The configuration key holding the implementation.
     * @return void
     */
    private function bindImplementation(string $contract, string $configKey): void
    {
        $this->app->bind($contract, static function (Container $app) use ($contract, $configKey): object {
            $implementation = $app->make($app->make(DejaConfig::class)->implementation($configKey));

            if (! $implementation instanceof $contract) {
                throw InvalidConfiguration::forKey($configKey, "a class implementing {$contract}");
            }

            return $implementation;
        });
    }

    /**
     * Map each migration to its published path, in the order they must run.
     *
     * Files are listed one by one: older Laravel 11 releases publish a directory in filesystem order,
     * which could date the meta column migration before the table it alters.
     *
     * @return array<string, string> The source and published paths.
     */
    private function migrations(): array
    {
        $migrations = [];

        foreach (['2026_12_14_000000_create_deja_keys_table.php', '2026_12_14_000001_add_meta_to_deja_keys_table.php'] as $file) {
            $migrations[__DIR__."/../database/migrations/{$file}"] = $this->app->databasePath("migrations/{$file}");
        }

        return $migrations;
    }
}
