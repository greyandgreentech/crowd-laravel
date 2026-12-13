<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Facades;

use GreyAndGreenTech\CrowdLaravel\ActivityTracker;
use Illuminate\Support\Facades\Facade;

/** @method static bool track(string|int $externalId, array<string, mixed> $metadata = []) */
final class Crowd extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ActivityTracker::class;
    }
}
