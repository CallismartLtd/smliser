# Maintenance

Keep the platform healthy: diagnostics, health checks, maintenance mode, and the package signing key.

## Site health

**Tools → Site Health** checks the setup: PHP version and extensions, database connection, file permissions, and background processing. It tells you what is missing and what each extension is for.

From the shell:

```bash
php smliser installer check
```

## System diagnostics

**Tools → System Diagnostics** runs deeper checks and reports problems with configuration, email, cache, and background jobs.

From the shell:

```bash
php smliser diagnose
```

## Maintenance mode

Put the site in maintenance mode when you are doing work that should not run against live traffic:

```bash
php smliser maintenance enable
php smliser maintenance disable
```

Or from **Tools → Maintenance**. While maintenance mode is on, visitors see a maintenance page instead of the site. You can renew a bypass to let yourself in during maintenance.

| Action | Command |
|---|---|
| Enable maintenance mode | `php smliser maintenance enable` |
| Disable maintenance mode | `php smliser maintenance disable` |
| Renew a bypass | `php smliser maintenance bypass` |

## Signing key

To sign the packages you host (hosting attestation), set `SMLISER_ATTESTATION_SIGNING_KEY` in `.env`. **Tools → Signing Key** explains how to create an Ed25519 signing key and shows the public key and fingerprint.

Give the public key to app owners so their update clients accept only packages you signed. App types that require attestation refuse new packages without it.

## Backups

Smart License Server does not include a built-in backup tool. Back up:

- `.env` (settings and secrets)
- `storage/` (uploads, hosted apps, logs, cache, extensions, themes)
- The database (MySQL, MariaDB, PostgreSQL, or SQLite file)

Before an update, the updater creates a code backup you can roll back, but that is not a substitute for a database and storage backup.

## Diagnostics commands

| Command | What it does |
|---|---|
| `php smliser installer check` | Checks the server and application files. |
| `php smliser diagnose` | Runs system diagnostics. |
| `php smliser maintenance enable/disable` | Turns maintenance mode on or off. |
| `php smliser schedule run` | Runs due scheduled jobs (health-related cleanup). |

## Related guides

- [Administration — background processing](background-processing.md)
- [Administration — updates](updates.md)
- [Reference — environment variables](../reference/environment-variables.md)
- [Reference — troubleshooting](../reference/troubleshooting.md)
