<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel;

use GreyAndGreenTech\CrowdLaravel\Client\CrowdClient;
use GreyAndGreenTech\CrowdLaravel\Middleware\TrackActivity;
use Illuminate\Routing\Router;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class CrowdServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('crowd-laravel')->hasConfigFile('crowd');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(CrowdClient::class);
        $this->app->singleton(ActivityTracker::class);
    }

    public function packageBooted(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('crowd', TrackActivity::class);
    }
}
