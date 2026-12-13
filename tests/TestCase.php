<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Tests;

use GreyAndGreenTech\CrowdLaravel\CrowdServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CrowdServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'cache.default' => 'array',
            'queue.default' => 'database',
            'crowd.url' => 'https://crowd.example.test',
            'crowd.token' => 'test-environment-token',
        ]);
    }
}
