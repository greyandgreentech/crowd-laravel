<?php

declare(strict_types=1);

namespace Verification\CrowdLaravel\Facades;

use Illuminate\Support\Facades\Facade;
use Verification\CrowdLaravel\ActivityTracker;

/** @method static bool track(string|int $externalId, array<string, mixed> $metadata = []) */
final class Crowd extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ActivityTracker::class;
    }
}
