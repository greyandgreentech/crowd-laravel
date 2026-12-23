# Changelog

## v0.0.2 - 2026-12-23

- Count distinct active users in the application cache and send a snapshot every minute by default. Set `CROWD_REPORTING_MODE=activities` to keep the individual reports from v0.0.1.
- Register `crowd:snapshot` and its schedule automatically. Set `CROWD_AUTO_SCHEDULE=false` to manage the schedule yourself.
- Enable middleware groups through `CROWD_MIDDLEWARE_GROUPS` and adjust the five-minute activity window with `CROWD_ACTIVE_WINDOW`.

## v0.0.1 - 2026-12-14

- Add opt-in middleware and facade activity tracking.
- Add configurable identity and metadata resolution, cache throttling, and asynchronous delivery.
- Add the Crowd HTTP client, integration documentation, and automated tests.
