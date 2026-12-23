<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel;

use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Data\ActivityData;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockProvider;
use RuntimeException;

final class ActiveUsers
{
    public function __construct(
        private CacheManager $cache,
        private CrowdClient $client,
    ) {}

    public function record(ActivityData $activity): void
    {
        $window = max(1, (int) config('crowd.active_window'));
        if ($activity->timestamp <= now()->timestamp - $window) {
            return;
        }

        $store = $this->cache->store(config('crowd.cache_store'))->getStore();
        if (! $store instanceof LockProvider) {
            throw new RuntimeException('Crowd requires an atomic lock provider.');
        }

        // Partition by the first hex digit so independent workers can update different buckets.
        $id = hash_hmac('sha256', $activity->externalId, (string) config('app.key'));
        $key = $this->prefix().$id[0];
        $store->lock($key.':lock', 10)->block(3, static function () use ($store, $key, $id, $activity, $window): void {
            $users = self::recent($store->get($key) ?? [], now()->timestamp - $window);
            $users[$id] = max($users[$id] ?? 0, $activity->timestamp);

            if (! $store->put($key, $users, $window)) {
                throw new RuntimeException('Could not cache Crowd activity.');
            }
        });
    }

    public function count(): int
    {
        $prefix = $this->prefix();
        $keys = array_map(static fn (int $bucket): string => $prefix.dechex($bucket), range(0, 15));
        $buckets = $this->cache->store(config('crowd.cache_store'))->getStore()->many($keys);
        $cutoff = now()->timestamp - max(1, (int) config('crowd.active_window'));
        $count = 0;

        foreach ($buckets as $users) {
            $count += count(self::recent($users ?? [], $cutoff));
        }

        return $count;
    }

    private function prefix(): string
    {
        return 'crowd:active:'.$this->client->integrationKey().':';
    }

    /**
     * @param  array<string, int>  $users
     * @return array<string, int>
     */
    private static function recent(array $users, int $cutoff): array
    {
        return array_filter($users, static fn (int $timestamp): bool => $timestamp > $cutoff);
    }
}
