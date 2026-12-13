<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Client;

use DateTimeImmutable;
use GreyAndGreenTech\CrowdLaravel\Data\ActivityData;
use GreyAndGreenTech\CrowdLaravel\Exceptions\DeliveryException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Throwable;

final class CrowdClient
{
    public function __construct(
        private Factory $http,
        private Repository $config,
        private Application $app,
    ) {}

    public function configured(): bool
    {
        $url = $this->config->get('crowd.url');
        $token = $this->config->get('crowd.token');

        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! is_string($token) || preg_match('/\A[!-~]+\z/', $token) !== 1) {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false || isset($parts['user'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme === 'https' || ($scheme === 'http' && $this->app->environment('local', 'testing'));
    }

    public function report(ActivityData $activity): void
    {
        $this->reportBatch([$activity]);
    }

    /** @param list<ActivityData> $activities */
    public function reportBatch(array $activities): void
    {
        if ($activities === []) {
            return;
        }

        if (! $this->configured()) {
            throw new DeliveryException(false);
        }

        try {
            $response = $this->http->asJson()
                ->acceptJson()
                ->withToken((string) $this->config->get('crowd.token'))
                ->withoutRedirecting()
                ->connectTimeout(max(1, (int) $this->config->get('crowd.connect_timeout')))
                ->timeout(max(1, (int) $this->config->get('crowd.timeout')))
                ->post(rtrim((string) $this->config->get('crowd.url'), '/').'/api/v1/activities', [
                    'users' => array_map(static fn (ActivityData $activity): array => $activity->payload(), $activities),
                ]);
        } catch (ConnectionException) {
            throw new DeliveryException(true);
        } catch (Throwable) {
            throw new DeliveryException(false);
        }

        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $retryable = in_array($status, [408, 425, 429], true) || $response->serverError();

        throw new DeliveryException($retryable, $retryable ? $this->retryAfter($response->header('Retry-After')) : 0);
    }

    private function retryAfter(?string $header): int
    {
        $header = trim($header ?? '');

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $header);

        return $date === false ? 0 : max(0, $date->getTimestamp() - now()->timestamp);
    }
}
