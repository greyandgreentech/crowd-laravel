<?php

declare(strict_types=1);

use GreyAndGreenTech\CrowdLaravel\ActiveUsers;
use GreyAndGreenTech\CrowdLaravel\Data\ActivityData;
use GreyAndGreenTech\CrowdLaravel\Facades\Crowd;
use GreyAndGreenTech\CrowdLaravel\Jobs\ReportActivity;
use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

it('schedules one guarded snapshot every minute without application code', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'crowd:snapshot'));
    $event = $events->sole();

    expect($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2)
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeTrue();

    config()->set('crowd.enabled', false);
    expect($event->filtersPass(app()))->toBeFalse();
    config()->set(['crowd.enabled' => true, 'crowd.token' => null]);
    expect($event->filtersPass(app()))->toBeFalse();
});

it('lets applications choose middleware groups and manage scheduling from the environment', function () {
    expect(config('crowd.middleware_groups'))->toBe([]);
    $env = Env::getRepository();
    $env->set('CROWD_MIDDLEWARE_GROUPS', 'web, api, web, auth, ');
    $env->set('CROWD_AUTO_SCHEDULE', 'false');

    try {
        $this->refreshApplication();
        Queue::fake();
        Route::middleware('web')->get('/automatic', fn () => 'ok');
        $this->actingAs(new GenericUser(['id' => 42]))->get('/automatic')->assertOk();
        Queue::assertPushed(ReportActivity::class, 1);
        expect(app('router')->getMiddlewareGroups()['api'])->toContain('crowd')
            ->and(app('router')->hasMiddlewareGroup('auth'))->toBeFalse()
            ->and(collect(app('router')->getMiddlewareGroups()['web'])->filter(fn ($item) => $item === 'crowd'))->toHaveCount(1);
        foreach (app(Schedule::class)->events() as $event) {
            expect((string) $event->command)->not->toContain('crowd:snapshot');
        }
        Http::fake();
        $this->artisan('crowd:snapshot')->assertSuccessful();
        Http::assertSentCount(1);
    } finally {
        $env->clear('CROWD_MIDDLEWARE_GROUPS');
        $env->clear('CROWD_AUTO_SCHEDULE');
    }
});

it('counts distinct users by the latest activity time and reports zero after expiry', function () {
    $this->freezeSecond();
    Http::fake(['crowd.example.test/*' => Http::response(status: 201)]);
    $now = now()->timestamp;
    Bus::dispatchNow(new ReportActivity(new ActivityData('first', $now, ['role' => 'staff'])));
    Bus::dispatchNow(new ReportActivity(new ActivityData('second', $now - 100)));
    Bus::dispatchNow(new ReportActivity(new ActivityData('first', $now - 150)));
    Http::assertNothingSent();

    $this->artisan('crowd:snapshot')->expectsOutputToContain('2 active users')->assertSuccessful();
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://crowd.example.test/api/v1/activity-snapshots'
        && $request->hasHeader('Authorization', 'Bearer test-environment-token')
        && $request->hasHeader('Content-Type', 'application/json')
        && $request->data() === ['active_users' => 2, 'recorded_at' => gmdate('Y-m-d\TH:i:s\Z', $now)]);
    $this->travel(200)->seconds();
    $this->artisan('crowd:snapshot')->assertSuccessful();
    $this->travel(100)->seconds();
    $this->artisan('crowd:snapshot')->assertSuccessful();
    expect(Http::recorded()->map(fn ($pair) => $pair[0]['active_users'])->all())->toBe([2, 1, 0]);
});

it('keeps counts and pending jobs scoped to the original integration', function (string $key, string $value) {
    Http::fake();
    Queue::fake();
    $original = config($key);
    expect(Crowd::track('first'))->toBeTrue();
    $job = Queue::pushed(ReportActivity::class)->sole();
    Bus::dispatchNow($job);
    expect(app(ActiveUsers::class)->count())->toBe(1);
    config()->set($key, $value);
    Bus::dispatchNow($job);
    expect(app(ActiveUsers::class)->count())->toBe(0);
    Http::assertNothingSent();
    config()->set($key, $original);
    expect(app(ActiveUsers::class)->count())->toBe(1);
})->with([
    ['crowd.token', 'new-environment'],
    ['crowd.url', 'https://another.example.test'],
    ['crowd.reporting_mode', 'activities'],
]);

it('drops jobs outside either the active window or the maximum report age', function (int $window, int $age) {
    $this->freezeSecond();
    config()->set(['crowd.active_window' => $window, 'crowd.max_report_age' => $age]);
    Bus::dispatchNow(new ReportActivity(new ActivityData('old', now()->timestamp - 90)));
    Bus::dispatchNow(new ReportActivity(new ActivityData('recent', now()->timestamp - 89)));
    expect(app(ActiveUsers::class)->count())->toBe(1);
})->with([[90, 300], [300, 90]]);

it('uses the selected cache for collection and never sends a zero on a cache error', function () {
    Http::fake();
    config()->set(['cache.stores.tracking' => ['driver' => 'array'], 'crowd.cache_store' => 'tracking']);
    Bus::dispatchNow(new ReportActivity(new ActivityData('user', now()->timestamp)));
    expect(app(ActiveUsers::class)->count())->toBe(1);
    config()->set('crowd.cache_store', 'array');
    expect(app(ActiveUsers::class)->count())->toBe(0);
    config()->set('crowd.cache_store', 'missing-store');
    $this->artisan('crowd:snapshot')->expectsOutputToContain('activity cache')->assertFailed();
    Http::assertNothingSent();
});

it('skips automatic scheduling for disabled or per-user reporting', function (string $key, string $value) {
    $env = Env::getRepository();
    $env->set($key, $value);

    try {
        $this->refreshApplication();
        $events = collect(app(Schedule::class)->events());
        expect($events->contains(fn ($event) => str_contains((string) $event->command, 'crowd:snapshot')))->toBeFalse();
    } finally {
        $env->clear($key);
    }
})->with([['CROWD_ENABLED', 'false'], ['CROWD_REPORTING_MODE', 'activities']]);

it('skips disabled, invalid or per-user configurations', function (string $key, mixed $value) {
    Http::fake();
    config()->set($key, $value);
    $this->artisan('crowd:snapshot')->assertFailed();
    Http::assertNothingSent();
})->with([
    ['crowd.enabled', false],
    ['crowd.token', null],
    ['crowd.url', 'invalid'],
    ['crowd.reporting_mode', 'activities'],
]);

it('preserves the timestamp and count when retrying a temporary snapshot failure', function () {
    $this->freezeSecond();
    Http::fake(function () {
        $this->travel(1)->seconds();

        return Http::response(status: Http::recorded()->isEmpty() ? 503 : 200);
    });
    $this->artisan('crowd:snapshot')->assertSuccessful();
    Http::assertSentCount(2);
    expect(Http::recorded()[0][0]->data())->toBe(Http::recorded()[1][0]->data());
});

it('reports snapshot errors without exposing credentials or the server response', function (int $status) {
    Log::spy();
    Http::fake(['*' => Http::response('sensitive text', $status, ['Retry-After' => '60'])]);
    $message = "Crowd rejected the snapshot (HTTP {$status}).";
    $this->artisan('crowd:snapshot')->expectsOutput($message)->assertFailed();
    Log::shouldHaveReceived('warning')->once()->with($message);
    Http::assertSentCount(1);
})->with([302, 401, 403, 422, 429, 503]);
