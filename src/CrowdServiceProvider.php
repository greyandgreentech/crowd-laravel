<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel;

use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Commands\SendCrowdSnapshot;
use GreyAndGreenTech\CrowdLaravel\Middleware\TrackActivity;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class CrowdServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('crowd-laravel')
            ->hasConfigFile('crowd')
            ->hasCommand(SendCrowdSnapshot::class);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(CrowdClient::class);
        $this->app->singleton(ActivityTracker::class);
    }

    public function packageBooted(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('crowd', TrackActivity::class);

        $this->callAfterResolving(Kernel::class, static function () use ($router): void {
            foreach (config('crowd.middleware_groups', []) as $group) {
                $middleware = $router->getMiddlewareGroups()[$group] ?? null;
                if ($middleware !== null && ! in_array(TrackActivity::class, $middleware, true)) {
                    $router->pushMiddlewareToGroup($group, 'crowd');
                }
            }
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            if (! config('crowd.auto_schedule') || ! app(ActivityTracker::class)->snapshotsEnabled()) {
                return;
            }

            $schedule->command(SendCrowdSnapshot::class)
                ->everyMinute()
                ->onOneServer()
                ->withoutOverlapping(2)
                ->when(static fn (): bool => app(ActivityTracker::class)->snapshotsEnabled());
        });
    }
}
