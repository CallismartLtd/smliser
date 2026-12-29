# Reference — Troubleshooting

Practical troubleshooting based on actual application behaviour. Each entry gives the symptom, likely cause, diagnostic steps, and resolution.

## Installation

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Installer says a PHP extension is missing | Missing `sodium`, `zip`, or another required extension | `php smliser installer check` lists what is missing | Install/enable the extension; re-run the check |
| Installer cannot connect to the database | Wrong host, port, credentials, or driver | `php smliser installer test:db` | Fix `.env` database settings; use `127.0.0.1` not `localhost` for TCP |
| `.env` could be downloaded by visitors | Document root not set to `public/` (nginx/Caddy) | Open `https://your-domain/.env` in a browser | Set the document root to `public/` before running the installer |
| Setup token not found | `storage/setup/setup-token.json` not readable | Look in the application folder or run `php smliser installer token` | Fix file permissions; print the token |

## Database

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Database connection fails | Wrong driver, host, or credentials | `php smliser installer test:db` | Correct `.env`; confirm the database exists and the user can access it |
| Migrations fail | Database user lacks privileges | `php smliser migrate:status` | Grant the user create/alter/drop privileges |

## Email

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Emails not arriving | No provider configured, or PHP `mail()` is unreliable | **Settings → Email → Send test email** | Configure SMTP or an API provider; check `storage/logs/error.log` |
| Test email fails | Wrong SMTP host, port, or credentials | **Settings → Email** provider card | Verify the provider settings and `.env` credentials |
| `.env` secrets not saved | `.env` not writable by the web server | Try saving a provider in **Settings → Email** | Make `.env` writable by the application user, or set credentials in `.env` directly |

## Background processing

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Emails not sent | Schedule or queue worker not running | **Tools → Background Processing** | Set up cron (`php smliser schedule run` every minute) and a queue worker |
| Jobs pile up | Worker not running or crashing | `storage/logs/error.log`; worker process | Start `php smliser queue work`; check the PHP binary path (`SMLISER_PHP_BINARY`) |
| "No PHP binary found" | `SMLISER_PHP_BINARY` not set and PHP not found automatically | **Tools → Background Processing** says so | Set `SMLISER_PHP_BINARY` to the full PHP path in `.env` |

## API

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| `403 The REST API requires HTTPS` | Request over plain HTTP | `curl -i` the endpoint | Use HTTPS (or accept it on a local development copy) |
| `401 The API key could not be verified` | Invalid service account key | `Authorization: Bearer <key>` header | Create/verify the service account key in **Admin → Accounts** |
| `404` on a license endpoint | License not found, or not visible to the caller | Check license key and service ID | Confirm the license exists and belongs to the caller |

## License activation

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Activation refused | License expired, revoked, or at its activation limit | Check the license status in **My licenses** / **App licenses** | Deactivate a site to free a slot, or renew the license |
| Download fails | Download token expired | Reauthenticate with `download-token-reauthentication` | Request a new download token |

## Downloads

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Download returns 404 | Wrong document root or missing `public/` config | Open the download URL in a browser | Set the document root to `public/`; check `SMLISER_APP_URL` |
| Package too large to upload | `upload_max_filesize` / `post_max_size` | The upload error names the limit | Increase the PHP limits or split the release into artifacts |

## Updates and maintenance

| Symptom | Likely cause | Diagnosis | Resolution |
|---|---|---|---|
| Update fails signature check | Damaged download or wrong release key | `php smliser update check` | Re-download; confirm you are using an official release |
| Cannot roll back | A database migration has run | `php smliser update rollback` reports it | Restore from your own backup instead |
| Maintenance mode stuck | Bypass expired | **Tools → Maintenance** | Renew the bypass or disable maintenance mode |

## Where to get help

- **Tools → Site Health** and **Tools → System Diagnostics** in the admin dashboard.
- `storage/logs/error.log` for PHP errors.
- The repository at https://github.com/CallismartLtd/smliser.

## Related guides

- [Reference — errors](errors.md)
- [Administration — maintenance](../administration/maintenance.md)
- [Administration — background processing](../administration/background-processing.md)
