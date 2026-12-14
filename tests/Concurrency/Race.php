<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Concurrency;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Vherbaut\Deja\Contracts\IdempotencyStore;

/** Forks real processes that hit a store at the same instant, and collects what each one got. */
final class Race
{
    /**
     * Run the same operation in several forked processes released at the same instant.
     *
     * Connections are closed before forking so that no socket is shared, and each child
     * dies with SIGKILL so that it never runs the destructors or shutdown handlers of the parent.
     *
     * @param Application $app The application, whose connections are reset around the race.
     * @param Closure(): IdempotencyStore $makeStore Builds the store inside each child.
     * @param Closure(IdempotencyStore): string $operation The operation, returning a label of its result.
     * @param int $workers How many processes race.
     * @return list<string> The label returned by each process, or "error: ..." when it threw.
     */
    public static function run(Application $app, Closure $makeStore, Closure $operation, int $workers = 12): array
    {
        $directory = sys_get_temp_dir().'/deja-race-'.Str::random(8);
        mkdir($directory);
        self::disconnect($app);

        $startAt = microtime(true) + 0.4;
        $children = [];

        for ($worker = 0; $worker < $workers; $worker++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('pcntl_fork failed.');
            }

            if ($pid === 0) {
                self::child($makeStore, $operation, $startAt, "{$directory}/{$worker}");
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = [];

        for ($worker = 0; $worker < $workers; $worker++) {
            $file = "{$directory}/{$worker}";
            $results[] = is_file($file) ? (string) file_get_contents($file) : 'error: no result';
            @unlink($file);
        }

        rmdir($directory);

        return $results;
    }

    /**
     * Run the operation in a child process, write its label, then kill the child.
     *
     * @param Closure(): IdempotencyStore $makeStore Builds the store.
     * @param Closure(IdempotencyStore): string $operation The operation.
     * @param float $startAt The instant every child starts at.
     * @param string $file Where to write the label.
     * @return never
     */
    private static function child(Closure $makeStore, Closure $operation, float $startAt, string $file): never
    {
        try {
            $store = $makeStore();

            while (microtime(true) < $startAt) {
                usleep(50);
            }

            file_put_contents($file, $operation($store));
        } catch (Throwable $throwable) {
            file_put_contents($file, 'error: '.$throwable->getMessage());
        }

        posix_kill(getmypid(), SIGKILL);

        exit(1);
    }

    /**
     * Close every networked database and Redis connection and forget built cache stores.
     *
     * The in-memory SQLite connection of the test case is kept: it holds no socket and closing it would drop its tables.
     *
     * @param Application $app The application.
     * @return void
     */
    private static function disconnect(Application $app): void
    {
        foreach (array_keys($app['db']->getConnections()) as $name) {
            if ($name !== 'testing') {
                $app['db']->purge($name);
            }
        }

        if ($app->bound('redis') && $app->resolved('redis')) {
            foreach (array_keys($app['redis']->connections() ?? []) as $name) {
                $app['redis']->purge($name);
            }
        }

        $app['cache']->forgetDriver(array_keys((array) $app['config']->get('cache.stores', [])));
    }
}
