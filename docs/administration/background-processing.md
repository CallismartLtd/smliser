# Background processing

Emails, notifications, license expiry reminders, and cleanup run in the background through a job queue and scheduler. Choose one way to run them; without background processing, emails and scheduled tasks do not run.

## How background processing works

Smart License Server uses a queue, worker, and scheduler:

- **Scheduler** (`php smliser schedule run`) — runs due scheduled jobs (email dispatch, expiry reminders, analytics pruning, cleanup). Run it every minute.
- **Queue worker** (`php smliser queue work`) — processes jobs from the queue. Keep it alive with systemd or supervisord so jobs start at once.

Jobs that miss their window are retried; failed jobs can be inspected and purged from the dashboard.

## Running background jobs

| Hosting | Set up |
|---|---|
| **VPS or dedicated server** | A crontab line running `php smliser schedule run` every minute, plus a queue worker (`php smliser queue work`) kept alive by systemd or supervisord. Jobs start at once. |
| **Shared hosting with a cron panel** (cPanel, Plesk, DirectAdmin) | One cron job every minute (or every 5): `cd /path/to/smart-license-server && php smliser cron` |
| **No cron at all** | An external cron service (cron-job.org, for example) requesting the cron URL shown on that page every 5–10 minutes. |

`php smliser cron` runs both the schedule and the queue in one command, convenient for shared hosting.

## Checking background processing

Open **Tools → Background Processing**. The page shows:

- The exact cron / worker lines for your server.
- Whether the schedule and queue are working.
- Recent job activity and failures.

From the shell:

```bash
php smliser schedule run      # run due scheduled jobs once
php smliser queue work        # process the queue (keeps running)
php smliser queue process     # process pending jobs once (via HTTP action)
```

## Background management actions

From **Tools → Background Processing** (or the corresponding admin JSON actions):

- **Run schedule** — execute due scheduled jobs now.
- **Process queue** — process pending queue jobs now.
- **Release stale jobs** — return stuck jobs to the queue.
- **Purge completed** — remove finished jobs.
- **Purge failed** — remove failed jobs.

## PHP binary

The queue worker, updates, and the development server need a PHP command-line binary. If the site cannot find PHP on its own, **Tools → Background Processing** or the update page says so. Set `SMLISER_PHP_BINARY` in `.env` to the full path (for example `/usr/local/php84/bin/php` on DirectAdmin). It must be the same PHP version the site runs on. Starting it needs `proc_open`, `proc_close`, `proc_get_status`, and `proc_terminate` enabled.

## Troubleshooting

| Symptom | Likely cause | Resolution |
|---|---|---|
| Emails not sent | The schedule or queue worker is not running. | Set up cron or the worker; check **Tools → Background Processing**. |
| Jobs pile up | The worker is not running or is crashing. | Check the worker process and `storage/logs/error.log`. |
| "No PHP binary found" | `SMLISER_PHP_BINARY` is not set and PHP can't be found automatically. | Set `SMLISER_PHP_BINARY` in `.env`. |

## Related guides

- [Administration — updates](updates.md)
- [Administration — maintenance](maintenance.md)
- [Reference — environment variables](../reference/environment-variables.md)
- [Reference — CLI commands](../reference/cli-commands.md)
