<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Commands;

use GreyAndGreenTech\CrowdLaravel\ActiveUsers;
use GreyAndGreenTech\CrowdLaravel\ActivityTracker;
use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Exceptions\DeliveryException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendCrowdSnapshot extends Command
{
    protected $signature = 'crowd:snapshot';

    protected $description = 'Send the current distinct active user count to Crowd';

    public function handle(ActivityTracker $tracker, ActiveUsers $users, CrowdClient $client): int
    {
        if (! $tracker->snapshotsEnabled()) {
            $this->warn('Crowd snapshots require enabled tracking, snapshot mode, a valid URL and a token.');

            return self::FAILURE;
        }

        try {
            $count = $users->count();
        } catch (Throwable) {
            return $this->failure('Could not read the Crowd activity cache.');
        }

        try {
            $status = $client->reportSnapshot($count);
        } catch (DeliveryException $exception) {
            return $this->failure($exception->status === null
                ? 'Crowd snapshot delivery failed.'
                : "Crowd rejected the snapshot (HTTP {$exception->status}).");
        }

        $this->info("Crowd accepted a snapshot of {$count} active users (HTTP {$status}).");

        return self::SUCCESS;
    }

    private function failure(string $message): int
    {
        Log::warning($message);
        $this->error($message);

        return self::FAILURE;
    }
}
