<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Stores;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Redis\RedisManager;
use Psr\Log\LoggerInterface;
use Vherbaut\Deja\Contracts\IdempotencyStore;
use Vherbaut\Deja\Exceptions\UnsafeStore;
use Vherbaut\Deja\Support\DejaConfig;

/** Builds the configured store and refuses cache stores that cannot guarantee atomic claims. */
final readonly class StoreFactory
{
    /**
     * Create the factory.
     *
     * @param Application $app The application, used to read the environment and given to extended drivers.
     * @param DejaConfig $config The package configuration.
     * @param ConnectionResolverInterface $db The database manager.
     * @param CacheFactory $cache The cache manager.
     * @param RedisManager $redis The Redis manager.
     * @param DriverRegistry $drivers The drivers added with Deja::extend().
     * @param LoggerInterface $logger The logger used for warnings.
     */
    public function __construct(
        private Application $app,
        private DejaConfig $config,
        private ConnectionResolverInterface $db,
        private CacheFactory $cache,
        private RedisManager $redis,
        private DriverRegistry $drivers,
        private LoggerInterface $logger,
    ) {}

    /**
     * Build the store named by deja.store, a driver added with Deja::extend() first.
     *
     * @return IdempotencyStore The store.
     *
     * @throws UnsafeStore When the driver is unknown or the cache store is unsafe.
     */
    public function make(): IdempotencyStore
    {
        $driver = $this->config->store();
        $factory = $this->drivers->factory($driver);

        if ($factory instanceof Closure) {
            $store = $factory($this->app);

            return $store instanceof IdempotencyStore ? $store : throw UnsafeStore::invalidDriver($driver, get_debug_type($store));
        }

        return match ($driver) {
            'database' => new DatabaseStore($this->db, $this->config->connection(), $this->config->table()),
            'redis' => new RedisStore($this->redis->connection($this->config->redisConnection())),
            'cache' => $this->cacheStore(),
            default => throw UnsafeStore::unknownDriver($driver),
        };
    }

    /**
     * Build the cache driver after checking that its store is safe.
     *
     * @return CacheStore The store.
     *
     * @throws UnsafeStore When the cache store cannot be used.
     */
    private function cacheStore(): CacheStore
    {
        $repository = $this->cache->store($this->config->cacheStore());
        $store = $repository->getStore();

        if ($store instanceof ArrayStore && ! $this->app->environment('testing')) {
            throw UnsafeStore::arrayOutsideTests();
        }

        if ($store instanceof FileStore) {
            $this->logger->warning('laravel-deja uses a file cache store: claims are only atomic on a single server. Use the database or redis driver in production.');
        }

        return new CacheStore($repository);
    }
}
