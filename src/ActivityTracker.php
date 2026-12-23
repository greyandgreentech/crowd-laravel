<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel;

use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Data\ActivityData;
use GreyAndGreenTech\CrowdLaravel\Jobs\ReportActivity;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class ActivityTracker
{
    private bool $warnedAboutQueue = false;

    public function __construct(
        private Repository $config,
        private CrowdClient $client,
        private CacheManager $cache,
        private QueueManager $queues,
        private Dispatcher $bus,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->config->get('crowd.enabled') && $this->client->configured();
    }

    public function snapshotsEnabled(): bool
    {
        return $this->config->get('crowd.reporting_mode') === 'snapshots' && $this->enabled();
    }

    /** @param array<string, mixed> $metadata */
    public function track(string|int $externalId, array $metadata = []): bool
    {
        try {
            if (! $this->enabled()) {
                return false;
            }

            $connection = (string) ($this->config->get('crowd.queue_connection') ?: $this->queues->getDefaultDriver());

            if (! $this->isAsynchronous($connection) || $this->queues->connection($connection) instanceof SyncQueue) {
                if (! $this->warnedAboutQueue) {
                    $this->warnedAboutQueue = true;
                    Log::warning('Crowd activity tracking requires an asynchronous queue connection.');
                }

                return false;
            }

            $activity = new ActivityData((string) $externalId, now()->timestamp, $metadata);
            $store = $this->cache->store($this->config->get('crowd.cache_store'))->getStore();

            if (! $store instanceof LockProvider) {
                Log::warning('Crowd activity tracking requires a cache store with atomic locks.');

                return false;
            }

            $integration = $this->client->integrationKey();
            $key = 'crowd:activity:'.$integration.':'.hash('sha256', $activity->externalId);
            $lock = $store->lock($key, max(1, (int) $this->config->get('crowd.reporting_interval')));

            if (! $lock->get()) {
                return false;
            }

            try {
                $this->bus->dispatch(
                    (new ReportActivity($activity, $integration))
                        ->onConnection($connection)
                        ->onQueue((string) $this->config->get('crowd.queue'))
                        ->beforeCommit()
                );
            } catch (Throwable $exception) {
                $lock->release();

                throw $exception;
            }

            return true;
        } catch (InvalidArgumentException) {
            rescue(static fn () => Log::warning('Crowd activity could not be queued. Check the activity data and queue configuration.'), report: false);
        } catch (Throwable) {
            rescue(static fn () => Log::warning('Crowd activity could not be queued.'), report: false);
        }

        return false;
    }

    /** @param list<string> $visited */
    private function isAsynchronous(string $connection, array $visited = []): bool
    {
        if (in_array($connection, $visited, true)) {
            return false;
        }

        $settings = $this->config->get("queue.connections.{$connection}", []);
        $driver = $settings['driver'] ?? null;

        if (in_array($driver, [null, 'sync', 'deferred', 'background', 'null'], true)) {
            return false;
        }

        if ($driver !== 'failover') {
            return true;
        }

        $fallbacks = $settings['connections'] ?? [];

        foreach ($fallbacks as $fallback) {
            if (! $this->isAsynchronous($fallback, [...$visited, $connection])
                || $this->queues->connection($fallback) instanceof SyncQueue) {
                return false;
            }
        }

        return $fallbacks !== [];
    }
}
