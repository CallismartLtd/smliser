# Command line (CLI)

Smart License Server is controlled from the command line with the `smliser` tool (run as `php smliser` from the application folder, or `smliser` when it is on PATH).

Run commands as the user that owns the application files. The console refuses to run as root; use `--allow-root` or `SMLISER_ALLOW_ROOT=1` to override, with a warning.

## Getting help

```bash
php smliser --help
php smliser <command> --help
php smliser completion help        # shell tab completion
```

## Interactive shell

```bash
php smliser -i
```

Tab completes commands, subcommands, and options.

## Command reference

### Installation

| Command | What it does |
|---|---|
| `php smliser installer check` | Checks the server and every application file against the release. |
| `php smliser installer test:db` | Tests the database connection in `.env` (`--manual` to test other settings). |
| `php smliser installer token` | Prints the setup token for the browser installer. |
| `php smliser installer help` | Lists every step (`make:dotenv`, `make:tables`, `make:admin`, …) and option. |
| `php smliser installer run` | Runs the installer: database, setup, administrator, finish. |

Scripted install example:

```bash
php smliser installer run \
  --app-url=https://licenses.example.com \
  --db-driver=mysql --host=localhost --dbname=smliser --username=smliser --password='…' \
  --admin-name='Jane Doe' --admin-email=jane@example.com --admin-password='…' \
  --lang=en_US
```

### Cache

| Command | What it does |
|---|---|
| `php smliser cache use-adapter <id>` | Switches the cache adapter (`runtime`, `binaryfile`, `apcu`, `memcached`, `redis`, `sqlitecache`). |

### Completion

| Command | What it does |
|---|---|
| `php smliser completion bash\|zsh\|fish` | Prints a shell completion script. |
| `php smliser completion help` | Explains how to install completion. |

### Cron

| Command | What it does |
|---|---|
| `php smliser cron` | Runs the schedule and the queue once (convenient for shared hosting). |

### Diagnose

| Command | What it does |
|---|---|
| `php smliser diagnose` | Runs system diagnostics (configuration, email, cache, background jobs). |

### Extensions

| Command | What it does |
|---|---|
| `php smliser extension install <slug\|zip>` | Installs an extension from the marketplace or a ZIP package. |
| `php smliser extension enable <slug>` | Loads an extension on the next request. |
| `php smliser extension disable <slug>` | Unloads an extension (refused while an enabled extension depends on it). |
| `php smliser extension update [--all]` | Updates installed extensions. |
| `php smliser extension remove <slug>` | Removes an extension (runs its uninstall hook). |

### Internationalization

| Command | What it does |
|---|---|
| `php smliser i18n make-pot` | Regenerates `languages/smliser.pot` from the source code. |
| `php smliser i18n init <locale>` | Creates a new translation catalog. |
| `php smliser i18n update` | Merges the pot into every `.po` catalog. |
| `php smliser i18n compile [<locale>]` | Compiles `.po` catalogs to `.l10n.php`, `.mo`, and JS catalogs. |
| `php smliser i18n status` | Shows translation progress per locale. |

### Maintenance

| Command | What it does |
|---|---|
| `php smliser maintenance enable` | Turns maintenance mode on. |
| `php smliser maintenance disable` | Turns maintenance mode off. |
| `php smliser maintenance bypass` | Renews a maintenance-mode bypass. |

### Migrations

| Command | What it does |
|---|---|
| `php smliser migrate` | Runs pending database migrations. |
| `php smliser migrate:rollback` | Rolls back the last migration batch. |
| `php smliser migrate:status` | Shows migration status. |

### Queue

| Command | What it does |
|---|---|
| `php smliser queue work` | Processes the queue (keeps running). |
| `php smliser queue process` | Processes pending jobs once. |
| `php smliser queue release-stale` | Returns stuck jobs to the queue. |
| `php smliser queue purge-completed` | Removes finished jobs. |
| `php smliser queue purge-failed` | Removes failed jobs. |

### Schedule

| Command | What it does |
|---|---|
| `php smliser schedule run` | Runs due scheduled jobs (email dispatch, expiry reminders, cleanup). |

### Server

| Command | What it does |
|---|---|
| `php smliser server` | Runs the application on PHP's built-in web server (for local trying). |

### Settings

| Command | What it does |
|---|---|
| `php smliser settings` | Reads and writes site settings. |

### Themes

| Command | What it does |
|---|---|
| `php smliser theme install <slug\|zip>` | Installs a theme. |
| `php smliser theme activate <slug>` | Activates a theme. |
| `php smliser theme update [--all]` | Updates installed themes. |
| `php smliser theme remove <slug>` | Removes a theme. |

### Updates

| Command | What it does |
|---|---|
| `php smliser update check` | Checks whether a new version is available. |
| `php smliser update run` | Downloads, verifies, backs up, and installs an update. |
| `php smliser update rollback` | Restores the previous version (no migration run since). |
| `php smliser update auto --mode=off\|security\|all` | Installs updates automatically. |
| `php smliser update backup-delete` | Deletes a stored backup. |

### Users

| Command | What it does |
|---|---|
| `php smliser user` | Creates and manages users. |
| `php smliser whoami` | Shows the current console user. |

### Hosted applications

| Command | What it does |
|---|---|
| `php smliser app` | Manages hosted applications. |
| `php smliser software` | Manages software-type applications. |
| `php smliser wpplugin` | Manages WordPress plugin applications. |
| `php smliser wptheme` | Manages WordPress theme applications. |

### Other

| Command | What it does |
|---|---|
| `php smliser test` | Runs self-tests. |

## Related guides

- [Reference — CLI commands](../reference/cli-commands.md)
- [Administration — background processing](../administration/background-processing.md)
- [Administration — updates](../administration/updates.md)
- [Administration — maintenance](../administration/maintenance.md)
- [Reference — environment variables](../reference/environment-variables.md)
