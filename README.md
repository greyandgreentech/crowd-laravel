# Crowd Laravel

Crowd Laravel counts distinct authenticated users active in the last five minutes. Every minute it sends Crowd a snapshot containing only the count and a UTC timestamp. The package registers the command, schedule and middleware alias through Laravel package discovery.

## Quick start

Use PHP 8.4 or 8.5 with Laravel 12 or 13. The application needs a working asynchronous queue, a persistent cache with atomic locks, and Laravel's scheduler.

### Install the package

For a local checkout of this branch next to the application, run these commands from the application directory.

```bash
composer config repositories.crowd path ../crowd-laravel
composer require "greyandgreentech/crowd-laravel:@dev"
```

Once v0.0.2 is available in your Composer repository, install it with `composer require "greyandgreentech/crowd-laravel:^0.0.2"`. The v0.0.1 release requires the upgrade steps below.

### Configure the application

Add these settings to the application's `.env`. Use the Crowd base URL and an environment token with the `activity-snapshots:write` ability. The example tracks authenticated web requests and uses a dedicated database queue.

```dotenv
CROWD_URL=https://crowd.example.com
CROWD_TOKEN=your-environment-token
CROWD_MIDDLEWARE_GROUPS=web
CROWD_QUEUE_CONNECTION=database
CROWD_QUEUE=crowd
```

If an existing worker consumes the application's default asynchronous queue, omit the last two lines. With the database driver, ensure the application's `jobs` table exists. Crowd needs no additional tables. Rebuild cached configuration and restart long-running workers after changing settings.

### Run the worker and scheduler

For the example above, run these commands in separate terminals during development. Reuse existing workers and schedulers if they already cover these tasks.

```bash
php artisan queue:work database --queue=crowd
php artisan schedule:work
```

In production, supervise the worker and run Laravel's `php artisan schedule:run` every minute. The package schedules `crowd:snapshot` automatically when snapshot tracking is enabled and the URL and token are configured. You can leave `routes/console.php` and the console kernel unchanged.

### Verify the integration

1. Run `php artisan schedule:list` and look for one `crowd:snapshot` entry.
2. Sign in and visit a monitored route. Confirm a worker processes `ReportActivity`.
3. Run `php artisan crowd:snapshot` to send a real snapshot immediately, or wait for the next scheduled run. The command prints the count and HTTP status on success.

## Upgrade from v0.0.1

- Update the Composer requirement to a version with snapshot support. If your app has its own snapshot adapter, remove its `ReportActivity` bus mapping, local activity collector, `crowd:snapshot` command and scheduled entry in the same deployment. The package job now records activity directly.
- Keep your existing route middleware or set `CROWD_MIDDLEWARE_GROUPS`. The package starts a fresh active-user window. Drain old jobs before switching credentials and restart the workers after deployment.
- For a server that accepts individual activity reports at `/api/v1/activities`, set `CROWD_REPORTING_MODE=activities` to retain v0.0.1 delivery. This disables automatic snapshots and sends user identifiers and optional metadata.

## Configuration

| Environment variable | Default | Purpose |
| --- | --- | --- |
| `CROWD_ENABLED` | `true` | Enables activity tracking and queued delivery. |
| `CROWD_URL` | Unset | Crowd base URL. Use HTTPS outside Laravel's `local` and `testing` environments. |
| `CROWD_TOKEN` | Unset | Crowd environment access token. |
| `CROWD_MIDDLEWARE_GROUPS` | Unset | Comma-separated existing middleware groups, such as `web` or `web,api`. Guests and unknown groups are skipped. |
| `CROWD_REPORTING_MODE` | `snapshots` | Use `snapshots` for active counts or `activities` for individual reports. |
| `CROWD_ACTIVE_WINDOW` | `300` | Seconds a user stays active after the most recent recorded activity. |
| `CROWD_AUTO_SCHEDULE` | `true` | Set to `false` to schedule snapshots yourself. The manual command remains available. |
| `CROWD_REPORTING_INTERVAL` | `60` | Minimum seconds between queued reports for the same user and integration. |
| `CROWD_CACHE_STORE` | App default | Cache store shared by the application, workers and scheduler for throttling and counting. |
| `CROWD_QUEUE_CONNECTION` | App default | Laravel asynchronous queue connection. |
| `CROWD_QUEUE` | `default` | Queue name the worker must consume. |
| `CROWD_CONNECT_TIMEOUT` | `2` | HTTP connection timeout in seconds. |
| `CROWD_TIMEOUT` | `5` | Total HTTP request timeout in seconds. |
| `CROWD_MAX_REPORT_AGE` | `300` | Maximum report age in seconds, including queue wait time. |

Keep the per-user reporting interval shorter than the active window. To customize guards, route exclusions or resolvers, publish the optional configuration with `php artisan vendor:publish --tag=crowd-laravel-config`. Set `excluded_routes` to route-name or request-path patterns such as `health.*` or `internal/*`.

## Monitor specific routes

For group-wide tracking, `CROWD_MIDDLEWARE_GROUPS=web` works with both `bootstrap/app.php` and older HTTP kernels. For finer control, leave the variable unset and place the `crowd` alias after authentication. This is useful for token-authenticated APIs where the route selects the guard.

```php
Route::middleware(['auth', 'crowd'])->group(function () {
    // Monitored routes.
});
```

## Authentication, identity, and metadata

The `guards` setting defaults to `[null]`, which uses Laravel's default guard. Set it to an ordered list such as `['subscriber', 'staff']` to use the first guard with an authenticated user. The default external identifier is the string form of `getAuthIdentifier()` and supports integers, UUIDs, ULIDs, and other strings. The worker uses a keyed hash of this identifier to count each user once per environment. If your guards or user models share ID ranges, return an identifier such as `staff:1001`.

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

Snapshot mode ignores metadata when counting users. Only individual reporting mode includes identifiers and metadata in HTTP requests. Metadata must contain arrays and JSON scalar values and fit within 4 KiB when JSON-encoded. External IDs may contain up to 512 UTF-8 bytes. Keep identifiers opaque and explicitly allowlist metadata fields. Keep names, email addresses, IP addresses, request bodies, passwords, tokens, and session identifiers out of metadata. Crowd encrypts activity jobs using Laravel's application key and omits response bodies, credentials, and user data from its diagnostics.

## Manual activity tracking

```php
use GreyAndGreenTech\CrowdLaravel\Facades\Crowd;

Crowd::track('1001');
Crowd::track('staff:1001', ['role' => 'staff']);
```

`track()` returns `true` when the activity was handed to the queue and `false` when it was skipped or could not be queued. It uses the same throttle as the middleware. Supply the same external identifier to share the throttle. Use manual tracking for known, authenticated users.

## Cache and queue behavior

The middleware and facade enqueue encrypted jobs and make no HTTP requests. A per-user lock throttles activity across both entry points. Cache and dispatch failures leave the application request running. Synchronous, deferred, background and null queue drivers are skipped. Failover queues must use asynchronous connections throughout.

The worker records the latest activity time for each user in the configured cache. Repeated or out-of-order jobs cannot move that time backwards. Jobs expire at the configured maximum age. New jobs are dropped if the worker uses a different endpoint, token or reporting mode.

Use the same cache store, prefix and application key for web processes, workers and the scheduler. File cache works on a single host with shared storage. Multiple hosts need shared storage such as Redis or a database. Laravel's array store is only suitable for tests. If multiple servers run the scheduler, share Laravel's scheduler cache too. The scheduled task runs on one server and prevents overlapping runs with a two-minute lock.

## Crowd API contract

The default command sends a bearer-authenticated `POST /api/v1/activity-snapshots` once per minute, including when the count is zero.

```json
{"active_users": 12, "recorded_at": "2026-12-23T01:00:00Z"}
```

The command makes up to three attempts for connection failures and temporary server errors, reusing the original payload. A rate limit or a positive `Retry-After` delay stops immediate retries. The next scheduled run measures a fresh count.

In `activities` mode the worker sends `POST /api/v1/activities` with a `users` array containing `external_id`, `recorded_at` and optional `metadata`. Temporary failures use `retry_attempts` and `retry_backoff` from `config/crowd.php`. The default is four attempts with 5-, 10- and 20-second delays. The worker honors a longer `Retry-After` when the job will still be fresh.

## Troubleshooting

- **No jobs appear**. Verify the route has the `crowd` middleware, the guard resolves an authenticated user, the route is not excluded, and the endpoint and token are configured.
- **The schedule is missing**. Check `CROWD_URL`, `CROWD_TOKEN`, `CROWD_ENABLED`, `CROWD_REPORTING_MODE` and `CROWD_AUTO_SCHEDULE`, then refresh the application's configuration cache.
- **An asynchronous queue warning appears**. Check the configured driver and all failover connections. Start a worker with the same connection and queue name.
- **Snapshots always show zero**. Check that the worker consumes the configured queue and shares a persistent cache with the scheduler. A successful dispatch only means the job was queued.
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

See the [changelog](CHANGELOG.md) and [MIT license](LICENSE.md).
