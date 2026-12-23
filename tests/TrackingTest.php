<?php

declare(strict_types=1);

use GreyAndGreenTech\CrowdLaravel\ActivityTracker;
use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Contracts\UserIdentifierResolver;
use GreyAndGreenTech\CrowdLaravel\Contracts\UserMetadataResolver;
use GreyAndGreenTech\CrowdLaravel\CrowdServiceProvider;
use GreyAndGreenTech\CrowdLaravel\Facades\Crowd;
use GreyAndGreenTech\CrowdLaravel\Jobs\ReportActivity;
use GreyAndGreenTech\CrowdLaravel\Middleware\TrackActivity;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

beforeEach(function () {
    Route::middleware('crowd')->get('/monitored', fn () => 'ok')->name('member.home');
    Route::get('/plain', fn () => 'ok');
    Http::fake();
});

it('declares discovery, registers services and exposes publishable settings', function () {
    $manifest = json_decode(file_get_contents(__DIR__.'/../composer.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['extra']['laravel']['providers'])->toContain(CrowdServiceProvider::class)
        ->and($manifest['extra']['laravel']['aliases']['Crowd'])->toBe(Crowd::class)
        ->and(app(ActivityTracker::class))->toBe(app(ActivityTracker::class))
        ->and(app(CrowdClient::class))->toBe(app(CrowdClient::class))
        ->and(app('router')->getMiddleware()['crowd'])->toBe(TrackActivity::class)
        ->and(config('crowd.reporting_interval'))->toBe(60);

    $path = config_path('crowd.php');
    $paths = ServiceProvider::pathsToPublish(CrowdServiceProvider::class, 'crowd-laravel-config');
    expect(array_values($paths))->toBe([$path]);
    expect(realpath(array_key_first($paths)))->toBe(realpath(__DIR__.'/../config/crowd.php'));
});

it('skips guests and routes without the middleware', function () {
    Queue::fake();
    $this->get('/monitored')->assertOk();
    $this->actingAs(new GenericUser(['id' => 42]))->get('/plain')->assertOk();
    Queue::assertNothingPushed();
});

it('skips disabled and misconfigured integrations', function (string $key, mixed $value) {
    Queue::fake();
    config()->set($key, $value);
    $this->actingAs(new GenericUser(['id' => 42]))->get('/monitored')->assertOk();
    expect(Crowd::track(42))->toBeFalse();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    ['crowd.enabled', false],
    ['crowd.url', null],
    ['crowd.token', null],
    ['crowd.token', "invalid\r\nToken"],
    ['crowd.reporting_mode', 'unknown'],
]);

it('honors excluded names and paths', function (string $pattern) {
    Queue::fake();
    config()->set('crowd.excluded_routes', [$pattern]);
    $this->actingAs(new GenericUser(['id' => 42]))->get('/monitored')->assertOk();
    Queue::assertNothingPushed();
})->with(['member.*', 'monit*']);

it('tracks authenticated activity with only the default external identifier', function () {
    Queue::fake();
    config()->set(['crowd.queue_connection' => 'database', 'crowd.queue' => 'activity']);
    $this->actingAs(new GenericUser(['id' => 42, 'email' => 'private@example.test']))
        ->get('/monitored?secret=value')->assertOk()->assertSee('ok');

    Queue::assertPushedOn('activity', ReportActivity::class, function (ReportActivity $job): bool {
        expect($job->connection)->toBe('database')
            ->and($job->activity->externalId)->toBe('42')
            ->and($job->activity->metadata)->toBe([])
            ->and(serialize($job))->not->toContain('private@example.test', 'secret=value', 'test-environment-token');

        return true;
    });
    Http::assertNothingSent();
});

it('uses the first authenticated guard and passes the request to resolvers', function () {
    Queue::fake();
    config()->set([
        'auth.guards.staff' => ['driver' => 'session', 'provider' => 'users'],
        'crowd.guards' => ['web', 'staff'],
        'crowd.identifier_resolver' => TestIdentifierResolver::class,
        'crowd.metadata_resolver' => TestMetadataResolver::class,
    ]);
    $this->actingAs(new GenericUser(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']), 'staff')
        ->get('/monitored')->assertOk();

    Queue::assertPushed(ReportActivity::class, fn (ReportActivity $job) => $job->activity->externalId === 'staff:01ARZ3NDEKTSV4RRFFQ69G5FAV'
        && $job->activity->metadata === ['role' => 'staff', 'route' => 'member.home']);
});

it('shares an expiring throttle across the middleware and facade', function () {
    Queue::fake();
    $this->freezeTime();
    $this->actingAs(new GenericUser(['id' => 'abc']))->get('/monitored')->assertOk();
    expect(Crowd::track('abc'))->toBeFalse();
    $this->travel(59)->seconds();
    expect(Crowd::track('abc'))->toBeFalse();
    $this->travel(1)->seconds();
    expect(Crowd::track('abc', ['role' => 'staff']))->toBeTrue();
    Queue::assertPushed(ReportActivity::class, 2);
});

it('uses independent throttles for different environment credentials and endpoints', function () {
    Queue::fake();
    expect(Crowd::track('1001'))->toBeTrue();
    config()->set('crowd.token', 'different-token');
    expect(Crowd::track('1001'))->toBeTrue();
    config()->set('crowd.url', 'https://other.example.test');
    expect(Crowd::track('1001'))->toBeTrue();
    Queue::assertPushed(ReportActivity::class, 3);
});

it('releases its throttle after a dispatch failure and keeps serving requests', function () {
    Log::spy();
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('private dispatch context'));
    $bus->shouldReceive('dispatch')->once()->andReturnNull();
    app()->instance(Dispatcher::class, $bus);
    $this->actingAs(new GenericUser(['id' => 42]))->get('/monitored')->assertOk();

    expect(Crowd::track(42))->toBeTrue();
    Log::shouldHaveReceived('warning')->once()->with('Crowd activity could not be queued.');
    Http::assertNothingSent();
});

it('refuses synchronous connections even when named differently or hidden behind failover', function (array $settings) {
    Log::spy();
    config()->set(['queue.default' => 'custom', 'queue.connections.custom' => $settings]);
    $this->actingAs(new GenericUser(['id' => 42]))->get('/monitored')->assertOk();
    expect(Crowd::track(42))->toBeFalse();
    Log::shouldHaveReceived('warning')->once()->with('Crowd activity tracking requires an asynchronous queue connection.');
    Http::assertNothingSent();
})->with([
    'renamed sync' => [['driver' => 'sync']],
    'failover' => [['driver' => 'failover', 'connections' => ['database', 'sync']]],
]);

it('rejects metadata that cannot safely be serialized or exceeds the size limit', function () {
    Queue::fake();
    expect(Crowd::track('abc', ['large' => str_repeat('x', 4096)]))->toBeFalse()
        ->and(Crowd::track('abc', ['object' => new GenericUser(['id' => 44])]))->toBeFalse()
        ->and(Crowd::track('abc', ['invalid' => INF]))->toBeFalse();
    Queue::assertNothingPushed();
});

it('keeps the application response when a resolver fails', function () {
    Queue::fake();
    config()->set('crowd.metadata_resolver', 'MissingResolver');
    $this->actingAs(new GenericUser(['id' => 42]))->get('/monitored')->assertOk();
    Queue::assertNothingPushed();
});

final class TestIdentifierResolver implements UserIdentifierResolver
{
    public function resolve(Authenticatable $user, Request $request, string $guard): string
    {
        return $guard.':'.$user->getAuthIdentifier();
    }
}

final class TestMetadataResolver implements UserMetadataResolver
{
    public function resolve(Authenticatable $user, Request $request, string $guard): array
    {
        return ['role' => $guard, 'route' => $request->route()->getName()];
    }
}

it('does not release another request’s lock when a dispatch fails after expiry', function () {
    $this->freezeTime();
    $bus = Mockery::mock(Dispatcher::class);
    app()->instance(Dispatcher::class, $bus);
    $bus->shouldReceive('dispatch')->once()->andReturnUsing(function () {
        $this->travel(60)->seconds();
        expect(Crowd::track('1001'))->toBeTrue();

        throw new RuntimeException('Dispatch failed after another request acquired the lock.');
    });
    $bus->shouldReceive('dispatch')->once()->andReturnNull();

    expect(Crowd::track('1001'))->toBeFalse()
        ->and(Crowd::track('1001'))->toBeFalse();
});

it('processes encrypted queue payloads in the selected reporting mode', function (string $mode) {
    $this->freezeSecond();
    config()->set('crowd.reporting_mode', $mode);
    config()->set('database.default', 'testing');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    expect(Crowd::track('private-id', ['role' => 'private-role']))->toBeTrue();
    Http::assertNothingSent();

    $job = Queue::connection('database')->pop('default');
    expect($job)->not->toBeNull()
        ->and($job->getRawBody())->not->toContain('private-id', 'private-role', 'test-environment-token');

    $job->fire();

    if ($mode === 'snapshots') {
        Http::assertNothingSent();
        $this->artisan('crowd:snapshot')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Illuminate\Http\Client\Request $request) => $request->data() === [
            'active_users' => 1,
            'recorded_at' => now()->toIso8601ZuluString(),
        ]);

        return;
    }

    Http::assertSentCount(1);
    Http::assertSent(fn (Illuminate\Http\Client\Request $request) => json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)['users'][0]['metadata'] === ['role' => 'private-role']);
})->with(['snapshots', 'activities']);
