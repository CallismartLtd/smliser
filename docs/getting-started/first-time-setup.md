# First-time setup

After you have placed the files and opened the installer, you complete four steps:

1. Database connection
2. Site setup
3. Administrator account
4. Finish

Both the browser installer and the CLI installer run these steps. They ask only for what is missing, skip steps that are already done, and can be stopped and run again at any time.

## Step 1: Database

Choose MySQL/MariaDB, PostgreSQL, or SQLite. The connection is tested, then saved to `.env`, together with a generated `SMLISER_SECRET` and `SMLISER_SALT`.

- **MySQL / PostgreSQL:** host, port, database name, user, and password.
- **SQLite:** the directory the database file is kept in and its file name (no database server needed).

`SMLISER_SECRET` and `SMLISER_SALT` are generated automatically when empty. Never reuse them across installations or change them on a live site: sessions, tokens, license activations, and other stored secrets depend on them.

## Step 2: Setup

The installer saves the site address, creates the storage folders, publishes the public files, and creates the database tables and default roles.

The site address (`SMLISER_APP_URL`) is the public URL of your installation, without a trailing slash, for example `https://licenses.example.com`. It is used in emails, API responses, download links, and checkout pages.

## Step 3: Administrator account

Create your system administrator account: name, email, and password. This account can do everything on the server — configure settings, manage users and organizations, and administer every hosted application.

The installer checks that the administrator's email domain can receive mail. When the check fails and nobody can answer (a script, a container build), it warns and keeps the address. Add `--skip-email-check` to skip the check on servers that cannot look up DNS.

While no account exists, only the owner of the application folder can create the first administrator from the command line.

## Step 4: Finish

The installer checks the installation and deletes the setup token. After this, anyone who knows the setup token can no longer use it to claim ownership of the installer.

## The setup token

The setup token proves you have access to the server. Find it in `storage/setup/setup-token.json` in the application folder, or print it with:

```bash
php smliser installer token
```

Whoever enters it first owns the installer; everyone else sees a "setting things up" page until it is finished.

## First-time setup from the command line

```bash
cd /path/to/smart-license-server
php smliser installer run
```

For a scripted install, answer everything in advance:

```bash
php smliser installer run \
  --app-url=https://licenses.example.com \
  --db-driver=mysql --host=localhost --dbname=smliser --username=smliser --password='…' \
  --admin-name='Jane Doe' --admin-email=jane@example.com --admin-password='…' \
  --lang=en_US
```

## Language during installation

Before the database exists there is no site setting or user preference, so the installers use a temporary language choice:

- **Web installer:** a language picker in the header of every installer page (a plain GET form, so it works without JavaScript) reloads the page with `?lang=`. The choice is kept in the `smliser_lang` cookie and the installer session. Order: `?lang=`, installer session, cookie, `Accept-Language`, English.
- **CLI:** `smliser installer run --lang=fr_FR`, or pick a number at the prompt `run` shows when translations are installed (Enter keeps English). `make:admin` accepts `--lang` too.

A language that was picked (not one detected from the browser) is saved as the **Site Language** when the installation finishes and as the administrator's own language when the account is created. Without a choice, the site language stays on automatic.

## What happens next

After setup, open the admin dashboard at your admin URL prefix (default: `https://your-domain/smliser-admin`) and sign in as the administrator you just created.

Your next tasks:

1. [Configure essential settings](../settings/general.md) — site language, contact emails, license defaults.
2. [Set up email](../settings/email.md) — choose a provider so system emails are delivered.
3. [Set up background processing](../administration/background-processing.md) — so emails, expiry reminders, and cleanup run.
4. [Register your first application](../application-owners/registering-applications.md) — then publish a release and create a license.
