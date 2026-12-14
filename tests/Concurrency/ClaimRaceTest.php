<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Vherbaut\Deja\Claims\Claimed;
use Vherbaut\Deja\Claims\InProgress;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Stores\CacheStore;
use Vherbaut\Deja\Stores\DatabaseStore;
use Vherbaut\Deja\Tests\Concurrency\Race;

beforeEach(function (): void {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('The pcntl and posix extensions are required for real concurrency tests.');
    }

    $sqlite = sys_get_temp_dir().'/deja-race.sqlite';
    @unlink($sqlite);
    touch($sqlite);

    config()->set('database.connections.race_sqlite', [
        'driver' => 'sqlite',
        'database' => $sqlite,
        'prefix' => '',
        'busy_timeout' => 10000,
        'journal_mode' => 'wal',
        'synchronous' => 'normal',
        'foreign_key_constraints' => true,
    ]);
    config()->set('database.connections.race_mysql', [
        'driver' => 'mysql',
        'host' => env('DEJA_MYSQL_HOST', '127.0.0.1'),
        'port' => env('DEJA_MYSQL_PORT', '3306'),
        'database' => env('DEJA_MYSQL_DATABASE', 'deja_testing'),
        'username' => env('DEJA_MYSQL_USERNAME', 'root'),
        'password' => env('DEJA_MYSQL_PASSWORD', ''),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ]);
    config()->set('database.connections.race_pgsql', [
        'driver' => 'pgsql',
        'host' => env('DEJA_PGSQL_HOST', '127.0.0.1'),
        'port' => env('DEJA_PGSQL_PORT', '5432'),
        'database' => env('DEJA_PGSQL_DATABASE', 'deja_testing'),
        'username' => env('DEJA_PGSQL_USERNAME', 'postgres'),
        'password' => env('DEJA_PGSQL_PASSWORD', 'postgres'),
        'charset' => 'utf8',
        'prefix' => '',
        'search_path' => 'public',
    ]);
    config()->set('database.redis.client', extension_loaded('redis') ? 'phpredis' : 'predis');
    config()->set('database.redis.race', [
        'host' => env('DEJA_REDIS_HOST', '127.0.0.1'),
        'port' => env('DEJA_REDIS_PORT', '6379'),
        'database' => env('DEJA_REDIS_DATABASE', '15'),
    ]);
    config()->set('cache.stores.race_redis', ['driver' => 'redis', 'connection' => 'race', 'lock_connection' => 'race']);
    config()->set('cache.stores.race_database', [
        'driver' => 'database',
        'connection' => 'race_sqlite',
        'table' => 'cache',
        'lock_connection' => 'race_sqlite',
        'lock_table' => 'cache_locks',
    ]);
    config()->set('cache.prefix', 'deja_race_'.Str::random(6).'_');
});

/**
 * Skip the test when a service is unreachable, or fail when DEJA_REQUIRE_SERVICES asks for every service.
 *
 * @param string $service The service name, for the message.
 * @param Closure(): void $probe Connects to the service, throwing when it is unreachable.
 * @return void
 */
function requireService(string $service, Closure $probe): void
{
    try {
        $probe();
    } catch (Throwable $throwable) {
        if (filter_var(getenv('DEJA_REQUIRE_SERVICES'), FILTER_VALIDATE_BOOLEAN)) {
            throw $throwable;
        }

        test()->markTestSkipped("{$service} is not reachable: {$throwable->getMessage()}");
    }
}

/**
 * Create a fresh deja_keys table on a connection.
 *
 * @param string $connection The connection name.
 * @return void
 */
function freshKeysTable(string $connection): void
{
    if ($connection === 'race_mysql') {
        requireService('MySQL', function (): void {
            $config = config('database.connections.race_mysql');
            $pdo = new PDO("mysql:host={$config['host']};port={$config['port']}", $config['username'], $config['password']);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$config['database']}`");
        });
    }

    if ($connection === 'race_pgsql') {
        requireService('PostgreSQL', fn () => app('db')->connection('race_pgsql')->getPdo());
    }

    $default = app('db')->getDefaultConnection();
    app('db')->setDefaultConnection($connection);
    $migration = require __DIR__.'/../../database/migrations/create_deja_keys_table.php';
    $migration->down();
    $migration->up();
    app('db')->setDefaultConnection($default);
}

/**
 * Create the cache and cache_locks tables of the database cache store.
 *
 * @return void
 */
function freshCacheTables(): void
{
    $schema = Schema::connection('race_sqlite');
    $schema->dropIfExists('cache');
    $schema->dropIfExists('cache_locks');
    $schema->create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->bigInteger('expiration')->index();
    });
    $schema->create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->bigInteger('expiration')->index();
    });
}

dataset('drivers', [
    'database on sqlite' => fn (): array => ['database', 'race_sqlite'],
    'database on mysql' => fn (): array => ['database', 'race_mysql'],
    'database on pgsql' => fn (): array => ['database', 'race_pgsql'],
    'cache on redis' => fn (): array => ['cache', 'race_redis'],
    'cache on the database cache store' => fn (): array => ['cache', 'race_database'],
]);

/**
 * Prepare the backend of a driver and return a factory for its store.
 *
 * @param array{0: string, 1: string} $driver The driver and its connection or cache store.
 * @return Closure(): IdempotencyStore The store factory, called inside each child.
 */
function prepareDriver(array $driver): Closure
{
    [$type, $name] = $driver;

    if ($type === 'database') {
        freshKeysTable($name);

        return fn (): IdempotencyStore => new DatabaseStore(app(ConnectionResolverInterface::class), $name, 'deja_keys');
    }

    if ($name === 'race_redis') {
        requireService('Redis', fn () => app('redis')->connection('race')->ping());
    } else {
        freshCacheTables();
    }

    return fn (): IdempotencyStore => new CacheStore(app(CacheFactory::class)->store($name));
}

/**
 * Label a claim result by its short class name.
 *
 * @param IdempotencyStore $store The store.
 * @param IdempotencyKey $key The key.
 * @param int $lease The lease in seconds.
 * @return string The label.
 */
function claimLabel(IdempotencyStore $store, IdempotencyKey $key, int $lease = 30): string
{
    return class_basename($store->claim($key, 'fp', $lease));
}

it('gives the key to exactly one of many processes claiming at once', function (array $driver): void {
    $makeStore = prepareDriver($driver);
    $key = new IdempotencyKey(new Scope('global', null), 'POST', 'race.test', '/race', Str::random(20));

    $results = Race::run($this->app, $makeStore, fn (IdempotencyStore $store): string => claimLabel($store, $key));

    expect(array_count_values($results))->toEqual([
        class_basename(Claimed::class) => 1,
        class_basename(InProgress::class) => 11,
    ]);
})->with('drivers');

it('lets exactly one process take over an expired lease', function (array $driver): void {
    $makeStore = prepareDriver($driver);
    $key = new IdempotencyKey(new Scope('global', null), 'POST', 'race.test', '/takeover', Str::random(20));
    $makeStore()->claim($key, 'fp', 1);
    sleep(2);

    $results = Race::run($this->app, $makeStore, fn (IdempotencyStore $store): string => claimLabel($store, $key));

    expect(array_count_values($results))->toEqual([
        class_basename(Claimed::class) => 1,
        class_basename(InProgress::class) => 11,
    ]);
})->with('drivers');
