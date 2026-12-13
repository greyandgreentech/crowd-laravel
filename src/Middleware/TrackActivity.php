<?php

declare(strict_types=1);

namespace GreyAndGreenTech\CrowdLaravel\Middleware;

use Closure;
use GreyAndGreenTech\CrowdLaravel\ActivityTracker;
use GreyAndGreenTech\CrowdLaravel\Contracts\UserIdentifierResolver;
use GreyAndGreenTech\CrowdLaravel\Contracts\UserMetadataResolver;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TrackActivity
{
    public function __construct(
        private ActivityTracker $tracker,
        private Auth $auth,
        private Repository $config,
        private Container $container,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if ($this->tracker->enabled()) {
                $this->track($request);
            }
        } catch (Throwable) {
            rescue(static fn () => Log::warning('Crowd could not resolve authenticated activity.'), report: false);
        }

        return $next($request);
    }

    private function track(Request $request): void
    {
        $excluded = (array) $this->config->get('crowd.excluded_routes');

        if ($request->routeIs(...$excluded) || ($excluded !== [] && $request->is(...$excluded))) {
            return;
        }

        foreach ((array) $this->config->get('crowd.guards') as $guard) {
            $user = $this->auth->guard($guard)->user();

            if ($user === null) {
                continue;
            }

            $name = $guard ?? (string) $this->config->get('auth.defaults.guard');
            $identifier = $this->config->get('crowd.identifier_resolver');
            $metadata = $this->config->get('crowd.metadata_resolver');

            /** @var UserIdentifierResolver|null $identifierResolver */
            $identifierResolver = $identifier === null ? null : $this->container->make($identifier);
            /** @var UserMetadataResolver|null $metadataResolver */
            $metadataResolver = $metadata === null ? null : $this->container->make($metadata);

            $this->tracker->track(
                $identifierResolver === null ? (string) $user->getAuthIdentifier() : $identifierResolver->resolve($user, $request, $name),
                $metadataResolver?->resolve($user, $request, $name) ?? [],
            );

            return;
        }
    }
}
