<?php

declare(strict_types=1);

namespace Verification\CrowdLaravel;

use Illuminate\Routing\Router;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Verification\CrowdLaravel\Client\CrowdClient;
use Verification\CrowdLaravel\Middleware\TrackActivity;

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
