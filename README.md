# Crowd Laravel

Crowd Laravel reports authenticated user activity from Laravel applications to Crowd, a centralized activity monitoring and analytics platform. Add the middleware to the routes you want to monitor, or record activity manually from application code. Crowd calculates concurrency, builds snapshots, and maintains history.

## Requirements

- PHP 8.4 or 8.5 and Laravel 12 or 13
- An asynchronous Laravel queue connection and a running worker
- A Laravel cache store that supports atomic locks

## Installation

> The package is currently staged in the [verification checkout](.crowd-verification/). The commands below apply after the package is finalized at the repository root. They use the intended vendor and namespace based on the adjacent Crowd repository’s owner.

The package supports Laravel's automatic package discovery. Until the package is available through your Composer repositories, configure a path repository pointing to your local checkout. For example, with the Laravel app and the package checked out side by side:

```bash
composer config repositories.crowd '{"type":"path","url":"../crowd-laravel","options":{"versions":{"greyandgreentech/crowd-laravel":"dev-main"}}}'
composer require greyandgreentech/crowd-laravel:dev-main
php artisan vendor:publish --tag=crowd-laravel-config
```

Once your Composer repository provides a tagged version, install with `composer require greyandgreentech/crowd-laravel`. Publishing the config is optional and gives you access to settings such as guards and resolvers.

## Configuration

| Environment variable | Default | Purpose |
| --- | --- | --- |
| `CROWD_ENABLED` | `true` | Enables activity tracking and queued delivery. |
| `CROWD_URL` | Unset | Crowd base URL. Use HTTPS outside Laravel's `local` and `testing` environments. |
| `CROWD_TOKEN` | Unset | Crowd environment access token. |
| `CROWD_REPORTING_INTERVAL` | `60` | Minimum seconds between queued reports for the same user and integration. |
| `CROWD_CACHE_STORE` | App default | Laravel cache store used for activity throttling. |
| `CROWD_QUEUE_CONNECTION` | App default | Laravel asynchronous queue connection. |
| `CROWD_QUEUE` | `default` | Queue name the worker must consume. |
| `CROWD_CONNECT_TIMEOUT` | `2` | HTTP connection timeout in seconds. |
| `CROWD_TIMEOUT` | `5` | Total HTTP request timeout in seconds. |
| `CROWD_MAX_REPORT_AGE` | `300` | Maximum report age in seconds, including queue wait time. |

In `config/crowd.php`, set `retry_attempts` and `retry_backoff` to configure delivery. The defaults allow four total attempts with 5-, 10-, and 20-second delays. If you configure additional attempts, the final delay repeats. Set `excluded_routes` to a list of route-name or request-path patterns, such as `health.*` or `internal/*`.

Refresh the application's configuration cache and restart queue workers after changing settings. Drain or discard pending activity jobs before pointing existing workers at a different Crowd environment. Pending jobs use the worker's current endpoint and token.

## Monitor routes

Place `crowd` after authentication on routes or route groups.

```php
Route::middleware(['auth', 'crowd'])->group(function () {
    // Monitored routes.
});
```

In Laravel 12 and 13, add the alias to a middleware group in the existing `withMiddleware` callback in `bootstrap/app.php`. This example appends Crowd to the `web` group, where session middleware has already run. Crowd skips guests.

```php
use Illuminate\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->appendToGroup('web', 'crowd');
})
```

If your upgraded app still uses an HTTP kernel, append `'crowd'` to the relevant group's list in `App\Http\Kernel::$middlewareGroups`.

## Authentication, identity, and metadata

The `guards` setting defaults to `[null]`, which uses Laravel's default guard. Set it to an ordered list such as `['subscriber', 'staff']` to use the first guard with an authenticated user. The default external identifier is the string form of `getAuthIdentifier()` and supports integers, UUIDs, ULIDs, and other strings. Crowd identifies users by environment and external identifier. If your guards or user models share ID ranges, return an identifier such as `staff:1001`.

Set `identifier_resolver` and `metadata_resolver` in `config/crowd.php` to container-resolvable class names. Laravel can inject dependencies into the resolver constructors. These classes are standalone examples:

```php
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use GreyAndGreenTech\CrowdLaravel\Contracts\UserIdentifierResolver;
use GreyAndGreenTech\CrowdLaravel\Contracts\UserMetadataResolver;

final class CrowdIdentifier implements UserIdentifierResolver
{
    public function resolve(Authenticatable $user, Request $request, string $guard): string
    {
        return $guard.':'.$user->getAuthIdentifier();
    }
}

final class CrowdMetadata implements UserMetadataResolver
{
    public function resolve(Authenticatable $user, Request $request, string $guard): array
    {
        return ['role' => $guard];
    }
}
```

Without a resolver, middleware sends only the external ID and activity timestamp. Metadata must contain arrays and JSON scalar values and fit within 4 KiB when JSON-encoded. External IDs may contain up to 512 UTF-8 bytes. Keep identifiers opaque and explicitly allowlist metadata fields. Keep names, email addresses, IP addresses, request bodies, passwords, tokens, and session identifiers out of metadata. Crowd encrypts activity jobs using Laravel's application key and omits response bodies, credentials, and user data from its diagnostics.

## Manual activity tracking

```php
use GreyAndGreenTech\CrowdLaravel\Facades\Crowd;

Crowd::track('1001');
Crowd::track('staff:1001', ['role' => 'staff']);
```

`track()` returns `true` when the activity was handed to the queue and `false` when it was skipped or could not be queued. It uses the same throttle as the middleware. Supply the same external identifier to share the throttle. Use manual tracking for known, authenticated users.

## Cache and queue behavior

The package requires no additional database tables, migrations, or user model changes. You can reuse the application's existing Laravel infrastructure tables for database-backed cache or queues, including Laravel's cache lock table when using the database cache. Redis is optional. For multi-instance deployments, use the same shared cache store across application instances. The throttle uses expiring locks scoped to the endpoint, environment credential, and external ID. The array store is suitable for tests.

Run a worker on the configured connection and queue:

```bash
php artisan queue:work database --queue=default
```

Trackers attempt to enqueue activity immediately, including inside an open application transaction. Time-sensitive reports are discarded without sending when they reach the maximum age. Temporary connection failures, HTTP 408, 425, 429, and server errors are retried. The worker uses the larger of the configured delay and a valid `Retry-After` value, as long as another attempt would still be within the age limit. Other HTTP failures stop delivery. Set Laravel's worker timeout above the HTTP timeout and below the queue's visibility timeout or `retry_after`.

Middleware and facade calls perform no Crowd HTTP requests. Synchronous, deferred, background, and null queue drivers are skipped with a diagnostic warning. Failover queues must use asynchronous connections throughout. A cache or dispatch error skips activity and leaves the application request running. A dispatch failure attempts to release its own throttle lock.

## Crowd API contract

The client sends `POST /api/v1/activities` with Bearer authentication and a JSON object containing a `users` array. Each activity includes an `external_id`, a UTC ISO 8601 `recorded_at` timestamp, and optional `metadata`. Crowd resolves the environment from the token. The client supports batches, and automatic tracking queues one activity per job. Network retries may resend a request when the first response was lost.

## Troubleshooting

- **No jobs appear**. Verify the route has the `crowd` middleware, the guard resolves an authenticated user, the route is not excluded, and the endpoint and token are configured.
- **An asynchronous queue warning appears**. Check the configured driver and all failover connections. Start a worker with the same connection and queue name.
- **Reports are discarded**. Check queue wait time, application and worker clocks, the age limit, credentials, and whether Crowd accepts the configured endpoint and payload.
- **Multiple application instances send overlapping reports**. Confirm they use the same shared cache store and prefix, and derive the same external identifiers.

## Development

```bash
composer install
composer test
composer format
composer analyse
```

The Pest and Orchestra Testbench suite uses HTTP fakes and requires no running Crowd instance. For contributions, keep changes focused and include regression coverage for behavior changes. Run the test suite, Pint, and PHPStan before opening a pull request.

See the [draft changelog](.crowd-verification/CHANGELOG.md).
