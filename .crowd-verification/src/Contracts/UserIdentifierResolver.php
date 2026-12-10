<?php

declare(strict_types=1);

namespace Verification\CrowdLaravel\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

interface UserIdentifierResolver
{
    public function resolve(Authenticatable $user, Request $request, string $guard): string|int;
}
