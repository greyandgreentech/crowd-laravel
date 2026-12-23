<?php

declare(strict_types=1);

use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Data\ActivityData;
use GreyAndGreenTech\CrowdLaravel\Jobs\ReportActivity;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config()->set('crowd.reporting_mode', 'activities');
});

it('sends a batch with JSON headers, bearer authentication and UTC timestamps', function () {
    Http::fake(['https://crowd.example.test/api/v1/activities' => Http::response(status: 202)]);
    $date = Carbon::parse('2026-12-10T09:30:00+08:00');
    app(CrowdClient::class)->reportBatch([
        new ActivityData('1001', $date->timestamp, ['role' => 'subscriber']),
        new ActivityData('a1ebcffd-d1fb-461d-89c2-56e46f9a24c2', $date->timestamp),
    ]);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://crowd.example.test/api/v1/activities'
        && $request->hasHeader('Authorization', 'Bearer test-environment-token')
        && $request->hasHeader('Accept', 'application/json')
        && $request->hasHeader('Content-Type', 'application/json')
        && json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) === ['users' => [
            ['external_id' => '1001', 'recorded_at' => '2026-12-10T01:30:00Z', 'metadata' => ['role' => 'subscriber']],
            ['external_id' => 'a1ebcffd-d1fb-461d-89c2-56e46f9a24c2', 'recorded_at' => '2026-12-10T01:30:00Z'],
        ]]);
});

it('applies timeouts and retries connection failures', function () {
    config()->set(['crowd.connect_timeout' => 3, 'crowd.timeout' => 7]);
    Http::globalMiddleware(function (callable $handler): callable {
        return function ($request, array $options) use ($handler) {
            expect($options['connect_timeout'])->toBe(3)->and($options['timeout'])->toBe(7);

            return $handler($request, $options);
        };
    });
    Http::fake(['*' => Http::failedConnection()]);
    $job = (new ReportActivity(new ActivityData('1001', now()->timestamp)))->withFakeQueueInteractions();
    $job->handle(app(CrowdClient::class));
    $job->assertReleased(5);
});

it('stops on permanent HTTP failures and logs only sanitized diagnostics', function (int $status) {
    Log::spy();
    Http::fake(['*' => Http::response('private server response test-environment-token', $status)]);
    $job = (new ReportActivity(new ActivityData('1001', now()->timestamp)))->withFakeQueueInteractions();
    $job->handle(app(CrowdClient::class));

    $job->assertNotReleased();
    Log::shouldHaveReceived('warning')->once()->with('Crowd activity delivery stopped.', ['retryable' => false]);
})->with([301, 400, 401, 403, 422]);

it('preserves the activity timestamp while retrying temporary failures', function () {
    $this->freezeTime();
    Http::fakeSequence()->pushStatus(503)->pushStatus(204);
    $job = (new ReportActivity(new ActivityData('1001', now()->timestamp)))->withFakeQueueInteractions();
    $job->handle(app(CrowdClient::class));
    $job->assertReleased(5);

    $this->travel(5)->seconds();
    $job->handle(app(CrowdClient::class));
    $timestamps = Http::recorded()->map(fn ($pair) => $pair[0]->data()['users'][0]['recorded_at']);
    expect($timestamps)->toHaveCount(2)->and($timestamps[1])->toBe($timestamps[0]);
});

it('honors Retry-After in seconds or HTTP-date format', function (bool $absolute) {
    $this->freezeTime();
    $header = $absolute ? gmdate(DATE_RFC7231, now()->timestamp + 37) : '37';
    Http::fake(['*' => Http::response(status: 429, headers: ['Retry-After' => $header])]);
    $job = (new ReportActivity(new ActivityData('1001', now()->timestamp)))->withFakeQueueInteractions();
    $job->handle(app(CrowdClient::class));
    $job->assertReleased(37);
})->with([true, false]);

it('uses configured backoff for subsequent attempts and stops on the final attempt', function (int $attempt, ?int $delay) {
    config()->set(['crowd.retry_attempts' => 3, 'crowd.retry_backoff' => [7, 14]]);
    Http::fake(['*' => Http::response(status: 503)]);
    $job = new ReportActivity(new ActivityData('1001', now()->timestamp));
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn($attempt);
    $delay === null ? $queueJob->shouldNotReceive('release') : $queueJob->shouldReceive('release')->once()->with($delay);
    $job->setJob($queueJob)->handle(app(CrowdClient::class));
})->with([[2, 14], [3, null]]);

it('never sends expired activity or schedules retries after its expiry', function () {
    Http::fake(['*' => Http::response(status: 429, headers: ['Retry-After' => '10'])]);
    $expired = (new ReportActivity(new ActivityData('1001', now()->timestamp - 300)))->withFakeQueueInteractions();
    $expired->handle(app(CrowdClient::class));
    Http::assertNothingSent();

    $nearExpiry = (new ReportActivity(new ActivityData('1001', now()->timestamp - 295)))->withFakeQueueInteractions();
    $nearExpiry->handle(app(CrowdClient::class));
    $nearExpiry->assertNotReleased();
    Http::assertSentCount(1);
});

it('permits HTTP in testing and requires HTTPS in production', function () {
    config()->set('crowd.url', 'http://localhost:8000');
    expect(app(CrowdClient::class)->configured())->toBeTrue();
    app()->instance('env', 'production');
    expect(app(CrowdClient::class)->configured())->toBeFalse();
});
