<?php

declare(strict_types=1);

namespace Verification\CrowdLaravel\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

interface UserMetadataResolver
{
    /** @return array<string, mixed> */
    public function resolve(Authenticatable $user, Request $request, string $guard): array;
}
