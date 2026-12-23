<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Jobs;

use GreyAndGreenTech\CrowdLaravel\ActiveUsers;
use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Data\ActivityData;
use GreyAndGreenTech\CrowdLaravel\Exceptions\DeliveryException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

final class ReportActivity implements ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly ActivityData $activity,
        private readonly ?string $integration = null,
    ) {}

    public function tries(): int
    {
        return max(1, (int) config('crowd.retry_attempts'));
    }

    public function handle(CrowdClient $client): void
    {
        $expiresAt = $this->activity->timestamp + max(1, (int) config('crowd.max_report_age'));

        if (! config('crowd.enabled') || ! $client->configured() || now()->timestamp >= $expiresAt
            || (isset($this->integration) && $this->integration !== $client->integrationKey())) {
            return;
        }

        if (config('crowd.reporting_mode') === 'snapshots') {
            app(ActiveUsers::class)->record($this->activity);

            return;
        }

        try {
            $client->report($this->activity);
        } catch (DeliveryException $exception) {
            $delays = array_values((array) config('crowd.retry_backoff'));
            $index = min($this->attempts() - 1, count($delays) - 1);
            $delay = max(1, (int) ($delays[$index] ?? 5), $exception->retryAfter);

            if ($exception->retryable && $this->attempts() < $this->tries()
                && $delay < $expiresAt - now()->timestamp) {
                $this->release($delay);

                return;
            }

            rescue(static fn () => Log::warning('Crowd activity delivery stopped.', [
                'retryable' => $exception->retryable,
            ]), report: false);
        }
    }
}
