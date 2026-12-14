<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Jobs;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Vherbaut\Deja\Jobs\Middleware\IdempotentJob;

/** A queued job protected by IdempotentJob, recording its runs and releases. */
final class SyncOrder implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var list<string> */
    public static array $log = [];

    /** @var (Closure(self): void)|null Extra work for the next run only, such as throwing or releasing; static because queued jobs are serialized. */
    public static ?Closure $nextRun = null;

    public ?int $timeout = null;

    /**
     * Create the job.
     *
     * @param int $orderId The order to sync.
     */
    public function __construct(
        public int $orderId,
    ) {}

    /**
     * Protect the job with an idempotency key.
     *
     * @return list<object> The job middleware.
     */
    public function middleware(): array
    {
        return [new IdempotentJob("sync-order:{$this->orderId}")];
    }

    /**
     * Sync the order.
     *
     * @return void
     */
    public function handle(): void
    {
        self::$log[] = "ran {$this->orderId}";

        $work = self::$nextRun;
        self::$nextRun = null;

        if ($work instanceof Closure) {
            $work($this);
        }
    }

    /**
     * Record a release instead of putting the job back on a queue.
     *
     * @param mixed $delay The delay in seconds.
     * @return void
     */
    public function release($delay = 0): void
    {
        self::$log[] = "released {$this->orderId} for {$delay}s";

        $this->job?->release(is_int($delay) ? $delay : 0);
    }
}
