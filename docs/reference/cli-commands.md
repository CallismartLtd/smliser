# CLI commands

Smart License Server is controlled from the command line with the `smliser` tool (run as `php smliser` from the application folder, or `smliser` when it is on PATH).

Run commands as the user that owns the application files. The console refuses to run as root; use `--allow-root` or `SMLISER_ALLOW_ROOT=1` to override, with a warning.

## Getting help

```bash
php smliser --help
php smliser <command> --help
php smliser completion help   # shell tab completion
php smliser -i                # interactive shell
```

## Command quick reference

### Installation

| Command | What it does |
|---|---|
| `php smliser installer check` | Checks the server and every application file against the release. |
| `php smliser installer test:db` | Tests the database connection in `.env`. |
| `php smliser installer token` | Prints the setup token for the browser installer. |
| `php smliser installer help` | Lists every step and option. |
| `php smliser installer run` | Runs the installer (database, setup, administrator, finish). |

### Cache

| Command | What it does |
|---|---|
| `php smliser cache use-adapter <id>` | Switches the cache adapter. |

### Completion

| Command | What it does |
|---|---|
| `php smliser completion bash\|zsh\|fish` | Prints a shell completion script. |
| `php smliser completion help` | Explains how to install completion. |

### Cron

| Command | What it does |
|---|---|
| `php smliser cron` | Runs the schedule and the queue once (shared hosting). |

### Diagnose

| Command | What it does |
|---|---|
| `php smliser diagnose` | Runs system diagnostics. |

### Extensions

| Command | What it does |
|---|---|
| `php smliser extension install <slug\|zip>` | Installs an extension. |
| `php smliser extension enable <slug>` | Loads an extension. |
| `php smliser extension disable <slug>` | Unloads an extension. |
| `php smliser extension update [--all]` | Updates installed extensions. |
| `php smliser extension remove <slug>` | Removes an extension. |

### Internationalization

| Command | What it does |
|---|---|
| `php smliser i18n make-pot` | Regenerates the POT template. |
| `php smliser i18n init <locale>` | Creates a new translation catalog. |
| `php smliser i18n update` | Merges the POT into every `.po`. |
| `php smliser i18n compile [<locale>]` | Compiles `.po` catalogs. |
| `php smliser i18n status` | Shows translation progress. |

### Maintenance

| Command | What it does |
|---|---|
| `php smliser maintenance enable` | Turns maintenance mode on. |
| `php smliser maintenance disable` | Turns maintenance mode off. |
| `php smliser maintenance bypass` | Renews a maintenance bypass. |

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
| `php smliser schedule run` | Runs due scheduled jobs. |

### Server

| Command | What it does |
|---|---|
| `php smliser server` | Runs PHP's built-in web server (local trying). |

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
| `php smliser update rollback` | Restores the previous version. |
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

## Scripted install example

```bash
php smliser installer run \
  --app-url=https://licenses.example.com \
  --db-driver=mysql --host=localhost --dbname=smliser --username=smliser --password='…' \
  --admin-name='Jane Doe' --admin-email=jane@example.com --admin-password='…' \
  --lang=en_US
```

## Related guides

- [Developers — CLI](../developers/cli.md)
- [Administration — background processing](../administration/background-processing.md)
- [Administration — updates](../administration/updates.md)
- [Reference — environment variables](environment-variables.md)
