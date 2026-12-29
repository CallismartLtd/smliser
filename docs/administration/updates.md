# Updates

Keep Smart License Server up to date. The updater verifies releases, backs up the current version, and can roll back as long as no database migration has run.

## Checking for updates

```bash
php smliser update check
```

Or open **Tools → Updates** in the admin dashboard. The page shows whether a new version is available and what changed.

## Installing an update

```bash
php smliser update run
```

The updater:

1. Verifies the release signature (Ed25519) and checksums before opening anything.
2. Backs up the current version.
3. Installs the new version.

If a database migration has run, rollback is no longer possible for that update.

## Rolling back

```bash
php smliser update rollback
```

Restores the previous version, as long as no database migration has run since the update.

## Automatic updates

```bash
php smliser update auto --mode=off|security|all
```

- `off` — never update automatically.
- `security` — install security updates only.
- `all` — install every available update.

Or use **Tools → Updates** in the admin dashboard.

## Delete a backup

```bash
php smliser update backup-delete
```

Remove a stored backup to free space. Only do this when you are confident you will not need to roll back.

## What updates do and don't do

- **Do:** replace application code, run database migrations, regenerate compiled assets.
- **Don't:** change your `.env`, your database data, or your uploaded packages and artifacts.
- **Don't:** uninstall or disable extensions or themes (they remain enabled).

## Update commands

| Command | What it does |
|---|---|
| `php smliser update check` | Checks whether a new version is available. |
| `php smliser update run` | Downloads, verifies, backs up, and installs an update. |
| `php smliser update rollback` | Restores the previous version (no migration run since). |
| `php smliser update auto --mode=...` | Installs updates automatically (off, security, all). |
| `php smliser update backup-delete` | Deletes a stored backup. |

## Related guides

- [Administration — background processing](background-processing.md) (updates need the PHP binary)
- [Administration — maintenance](maintenance.md)
- [Reference — environment variables](../reference/environment-variables.md)
- [Reference — CLI commands](../reference/cli-commands.md)
