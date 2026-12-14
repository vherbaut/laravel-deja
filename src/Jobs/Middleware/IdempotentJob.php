<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Jobs\Middleware;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use LogicException;
use Vherbaut\Deja\Coordinator\Busy;
use Vherbaut\Deja\Coordinator\Coordinator;
use Vherbaut\Deja\Coordinator\Decision;
use Vherbaut\Deja\Coordinator\Executed;
use Vherbaut\Deja\Coordinator\Replayed;
use Vherbaut\Deja\Data\IdempotencyKey;
use Vherbaut\Deja\Data\Scope;
use Vherbaut\Deja\Data\StoredResult;
use Vherbaut\Deja\Enums\ReleaseReason;
use Vherbaut\Deja\Support\DejaConfig;

/**
 * Job middleware that runs a queued job at most once per key.
 *
 * A finished key deletes the job without running it, a key running on another worker puts the job back on the queue,
 * and a job that throws, fails or releases itself releases the key so its retry runs.
 */
final readonly class IdempotentJob
{
    private const LEASE_MARGIN = 30;

    /**
     * Create the middleware.
     *
     * @param string $key The key, such as "sync-order:42".
     * @param int|null $ttl Seconds the key is remembered after the job finished, the configured ttl when null.
     * @param int|null $lease Seconds the key is held while the job runs, the job timeout plus a margin when null.
     */
    public function __construct(
        public string $key,
        public ?int $ttl = null,
        public ?int $lease = null,
    ) {}

    /**
     * Run the job unless its key already ran or is running.
     *
     * @param object $job The queued job.
     * @param Closure(object): mixed $next The rest of the job pipeline.
     * @return mixed The value of the pipeline, or null when the job did not run.
     *
     * @throws LogicException When the job cannot be put back on the queue, or the coordinator returns an unexpected outcome.
     */
    public function handle(object $job, Closure $next): mixed
    {
        if (! method_exists($job, 'release')) {
            throw new LogicException('IdempotentJob needs a job using the InteractsWithQueue trait, so it can put ['.$job::class.'] back on the queue while its key runs elsewhere.');
        }

        $container = Container::getInstance();
        $config = $container->make(DejaConfig::class);

        $outcome = $container->make(Coordinator::class)->run(
            key: new IdempotencyKey(new Scope('job', null), 'JOB', '', $job::class, $this->key),
            fingerprint: 'job',
            leaseSeconds: $this->lease ?? $this->leaseFor($job, $config),
            ttl: $this->ttl ?? $config->ttl(),
            callback: static fn (): mixed => $next($job),
            decide: static fn (): Decision => self::unfinished($job)
                ? Decision::release(ReleaseReason::JobUnfinished)
                : Decision::store(new StoredResult(200, [], '')),
        );

        if ($outcome instanceof Busy) {
            self::putBack($job, $outcome->retryAfter);

            return null;
        }

        return match (true) {
            $outcome instanceof Executed => $outcome->value,
            $outcome instanceof Replayed => null,
            default => throw new LogicException('Unexpected job outcome ['.$outcome::class.'].'),
        };
    }

    /**
     * Hold the key for the job timeout plus a margin, or for the configured lease.
     *
     * @param object $job The queued job.
     * @param DejaConfig $config The package configuration.
     * @return int The lease in seconds.
     */
    private function leaseFor(object $job, DejaConfig $config): int
    {
        $timeout = property_exists($job, 'timeout') ? $job->timeout : null;

        return is_int($timeout) && $timeout > 0 ? $timeout + self::LEASE_MARGIN : $config->lease();
    }

    /**
     * Tell whether the job released itself or failed, so it must run again.
     *
     * @param object $job The queued job.
     * @return bool True when the queue job was released or marked as failed.
     */
    private static function unfinished(object $job): bool
    {
        $queueJob = property_exists($job, 'job') ? $job->job : null;

        return $queueJob instanceof Job && ($queueJob->isReleased() || $queueJob->hasFailed());
    }

    /**
     * Put the job back on the queue after a delay.
     *
     * @param object $job The queued job.
     * @param int $delay The delay in seconds.
     *
     * @return void
     */
    private static function putBack(object $job, int $delay): void
    {
        if (method_exists($job, 'release')) {
            $job->release($delay);
        }
    }
}
