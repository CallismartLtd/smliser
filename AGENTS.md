# AGENTS.md

Guidance for AI coding agents (and humans) working on this repository.

## What this is

Smart License Server (`callismart/smart-license-server`): a PHP 8.4+ app that hosts
WordPress plugins, themes and other software, and issues, activates and
monetizes licenses for them. It runs **standalone**; other hosts plug in through
the `Environment` abstraction (see "Host environments" below).
Code is PSR-4 under `SmartLicenseServer\` → `src/`.

| Area | Where |
|---|---|
| Admin dashboard | `src/Admin/` (pages in `ContentHandlers/`), templates in `templates/admin/` |
| Client dashboard | `src/ClientDashboard/` (pages in `ContentHandlers/`, JSON actions in `ActionHandlers/`, menu in `ClientDashboardRegistry.php`), templates in `themes/default/templates/pages/client/` |
| Routes (every web request) | `src/Environments/Application/Web/HttpDispatcher.php` |
| Hosted apps | `src/HostedApps/` (`HostedAppsRegistry`, `HostingController`, `OwnerAppScope`) |
| Licenses, pricing | `src/Monetization/` (`License`, `LicensingService`, `Controller`; providers in `Providers/`, checkout and sale events in `Sales/`); guide in `docs/monetization.md` |
| Extensions, site themes | `src/Environments/Application/Extensions/` (extension libraries: `ExtensionLibraries` compiles one class map; extensions never register class loaders; `ExtensionLifecycle` enables, disables and removes them and runs their activation, deactivation and uninstall hooks; extension tables: `Schema\SchemaInstaller`), `.../Theming/`; examples in `official-extensions/`; guides in `docs/extensions.md`, `docs/themes.md` |
| Public REST API | `src/RESTAPI/` (`Versions/V1.php`, `Handlers/`) |
| Cache | Cache, groups and adapters (runtime, APCu, Redis, Memcached, SQLite) are the `callismart/cache` Composer package ([CallismartLtd/cache](https://github.com/CallismartLtd/cache)): change it there and release a new version. The app keeps `src/Cache/` (`CacheAdapterRegistry`, the admin cache page controller, provider icons) |
| Background jobs | Job queue, storage adapters, scheduler, worker, runner and heartbeats are the `callismart/background` Composer package ([CallismartLtd/background](https://github.com/CallismartLtd/background)): change it there and release a new version. The app keeps `src/Background/` (the job classes, `CoreSchedules`, `CodeChangeDetector`, `BackgroundSetup`, `BackgroundSources`) |
| Email | Transport (`Mailer`, providers, SMTP) is the `callismart/mail` Composer package ([CallismartLtd/Mail](https://github.com/CallismartLtd/Mail)): change it there and release a new version. The app keeps `src/Email/` (`EmailProvidersRegistry`, templates, preferences) |
| Security | `src/Security/` (`SecurityAwareTrait`, `Permission/DefaultRoles.php`, sessions) |
| Settings | `src/SettingsAPI/` (`Settings` site-wide, `UserSettings` per user) |
| Translations | Translator, catalogs, plural rules and the extract/merge/compile tools are the `callismart/i18n` Composer package ([CallismartLtd/i18n](https://github.com/CallismartLtd/i18n)): change it there and release a new version. The app keeps `src/I18n/TextDomain.php` (the `smliser` domain, `smliser_lang` cookie, helper names), the helpers in `src/Utils/functions/i18n-functions.php`, catalogs in `languages/`, guide in `docs/i18n.md` |
| DB migrations | `src/Schema/Migrations/`, registered in `src/Schema/MigrationRegistry.php` |

## Commands

```bash
composer install
vendor/bin/phpunit              # PHP tests (no database needed)
node tests/js/i18n.test.js      # JS translation helpers
composer cs:check               # code style (php-cs-fixer); cs:fix to apply
php -l path/to/File.php         # lint every PHP file you change
```

Tests build objects in memory; nothing runs against a real database or browser,
so say so when you report on database- or UI-heavy work.

## Code style

- `declare( strict_types = 1 );`, typed properties, parameter and return types.
- Tabs, LF, short arrays, braces on the same line, Yoda conditions (`null === $x`).
- One space inside parentheses (`foo( $a )`) and before return types (`function foo() : string`).
- Follow the existing pattern of the nearest similar class (page, action handler,
  template) instead of inventing a new structure.

## Rules that must not be broken

**Output and strings**
- Every user-facing string goes through the i18n helpers: `smliser__()`,
  `smliser_esc_html_e()`, `smliser_x()`, `smliser_n()`, ... (domain `smliser`); in JS
  `window.smliserI18n.__()`. Literal strings only, placeholders not concatenation,
  `translators:` comments for placeholders. Stored data stays in English.
- Escape all output with `escHtml()`, `escAttr()`, `escUrl()`.

**Security**
- Every state-changing request uses the existing CSRF middleware; client JSON
  actions go in the client `json` route group in `HttpDispatcher`.
- Check permissions and ownership server-side; never trust IDs, types or owners
  from the request. Unknown or foreign records answer **404**, missing capability **403**.
- For a record that belongs to an app (license, monetization, app files) use
  `check_record_app_ownership()` from `SecurityAwareTrait`: it **fails closed**
  (no resolvable app → system admin only). Never write `if ( $app ) check_app_ownership( $app )`.
- Client-dashboard app access goes through `HostedApps\OwnerAppScope`; app-owner
  license access through `ClientDashboard\AppOwnerScope`.
- The admin dashboard is for platform roles (`DefaultRoles::PLATFORM_ROLES`) only.
  Every admin page and admin JSON action belongs to an area in `Admin\AdminAreas`;
  anything not listed is the system administrator's (fail closed). A new admin
  page or action that other platform roles should use goes into that map, plus
  its own capability check where it runs. `admin.*` capabilities are never
  honoured inside an organization. To work on another owner's records use
  `Principal::acts_for_every_owner()`, never `is( 'system_admin' )` directly.

**Licenses and sites (product decisions)**
- In the dashboards, only the **owner of the license's app** (roles holding
  `monetization.license.uninstall_domain`: `resource_owner`, `organization_admin`,
  `resource_admin`, `license_manager`) or a system admin may free a site. A license
  holder sees sites read-only and may only deactivate the whole license; they can't
  reactivate it.
- The **public REST API** is different: anyone with the license key and service ID
  may uninstall (free) a licensed site. Don't add a site-secret requirement to it.
- Organization `viewer` and `analyst` roles get read-only access to their
  organization's apps.

## Host environments

The WordPress host was removed (last version: tag `v0.4.9-wordpress-final`);
hosting WordPress plugins and themes as app types stays a core feature. Hosts
extend `src/Environment.php` and provide infrastructure through container
bindings, **never routes or pages**: every web request goes through
`HttpDispatcher`. Don't branch application code on the host. The contract is in
`docs/host-environments.md` and checked by `tests/Environment/HostContractTest.php`.

## Translations workflow

After adding or changing strings:

1. Regenerate `languages/smliser.pot` with `SmartLicenseServer\I18n\TextDomain::extractor()`
   (sources: `src`, `templates`, `themes/default`, `assets/js`; base dir = repo root;
   keep the existing headers except `POT-Creation-Date`). The extractor warns about
   non-literal calls: fix them, don't ignore them.
2. `PoMerger::merge()` it into every `languages/smliser-<locale>.po` (not `smliser-js-*`).
3. Translate every new string in all 8 locales: ar, de_DE, es_ES, fr_FR, it_IT, pt_BR,
   ru_RU, zh_CN, reusing each catalog's existing wording. Catalogs must stay 100%.
4. `TextDomain::compiler()->compile()` each `.po` (writes `.l10n.php`, `.mo` and `smliser-js-*`).

The mail library (`callismart/mail`) translates through
`Callismart\Mail\Translation::__()`, which the extractor does not read. When
you add or change one of those strings, list it in
`src/Email/MailClientTranslations::strings()` too (`MailClientTranslationsTest` fails
until you do), then follow the steps above. The cache library (`callismart/cache`)
works the same way: `Callismart\Cache\Translation::__()`, listed in
`src/Cache/CacheClientTranslations::strings()` and checked by `CacheClientTranslationsTest`;
so does the background library (`callismart/background`): `Callismart\Background\Translation::__()`,
listed in `src/Background/BackgroundClientTranslations::strings()` and checked by
`BackgroundClientTranslationsTest`.

The `smliser i18n make-pot|update|compile|status` CLI commands do the same when the
app's console is available. Put one-off helper scripts outside the repo.

## Database changes

Built-in (canonical) roles take their capabilities from `DefaultRoles.php` on every
request; they are never stored, so changing a built-in role there reaches every
installation with the update and needs no migration. Only custom roles store their
capabilities (the `role_caps` table). When you add or change a capability check,
update `DefaultRoles.php` and the role matrix in `tests/Security/DefaultRolesTest.php`.

Other schema or data changes: add a reversible migration under
`src/Schema/Migrations/`, register it, and bump `SMLISER_DB_VER` in `src/constants.php`.

## Changelog

Every pull request that changes how the app behaves (features, fixes, security,
upgrade steps, removed features) adds its entries to `changelog.md`, in the same
pull request, before it is opened:

- Write under `## [Unreleased]`, in the sections `Added`, `Changed`, `Fixed`,
  `Removed`, `Security` or `Upgrade notes`. Create a section if it is missing.
- Describe what users and admins notice, not the code. Don't paste commit messages.
- Mention database migrations (with the new `SMLISER_DB_VER`), new settings,
  environment variables and anything an admin must do when updating.
- Internal-only changes (tests, refactors, CI, translations alone) need no entry.
- When merging, keep the entries from both sides.

On release, rename `[Unreleased]` to `[<version>] - <YYYY-MM-DD>` and start a new
empty `[Unreleased]` section above it.

## Git

- Work on a branch, not `main`. Keep unrelated changes out of your commits.
- `vendor/` and `GEMINI.md` are gitignored; never commit them.
- Update `changelog.md` before opening a pull request (see "Changelog").
- Several branches regenerating `languages/` always conflict: when merging, take
  either side for `languages/`, then regenerate once and refill translations from
  all branches.
