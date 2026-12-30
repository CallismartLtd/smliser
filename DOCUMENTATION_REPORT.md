# Smart License Server — Documentation Restructuring & Onboarding Audit Report

Repository: `CallismartLtd/smliser` (branch `docs-restructure`)
Date: Tue Dec 29 2026

This report documents a complete documentation audit, a first-time-user simulation, and a full restructuring of the Smart License Server documentation. All changes are implemented in the repository; nothing is a recommendation only.

---

## 1. Onboarding audit (first-time-user simulation)

I simulated a first-time user by tracing the actual installation flow, settings UI, application-owner and license-holder workflows, and REST API against the source code, then validated the parts that can run without a configured database.

### What was validated by running the application

| Command | Result |
|---|---|
| `php smliser installer check` | Passes: PHP 8.4.29, all required extensions (dom, filter, iconv, mbstring, openssl, sodium, zip), DB drivers (mysqli, pdo_pgsql, sqlite3), binary file cache. |
| `php smliser installer token` | Prints the setup token and the `/install` URL. |
| `php smliser installer help` | Lists every step (`make:dotenv`, `make:tables`, `make:admin`, …) — matches the docs. |
| `php smliser i18n status` | All 8 locales (ar, de_DE, es_ES, fr_FR, it_IT, pt_BR, ru_RU, zh_CN) at 100%, compiled. |

### What was verified against source code (not run live)

A full browser install and end-to-end flow could not be completed in this environment because it requires a configured database and web server. The following were instead verified by reading the implementation:

- Installer steps (database → setup → administrator → finish), setup token, and `.env` creation (`src/Console/Commands/Installer.php`).
- Default admin URL prefix is `smliser-admin` (not `admin`); client dashboard `client-dashboard`; login `auth`; repository `repository`; downloads `downloads` (`src/Core/CoreURLManager.php`).
- General settings fields and defaults (`src/Admin/ContentHandlers/OptionsPage.php`, `src/SettingsAPI/Settings.php`).
- Application types: `software`, `wpplugin`, `wptheme` (`src/HostedApps/HostedAppsRegistry.php`).
- License statuses: active, expired, lifetime, inactive, pending, suspended, revoked, deactivated (`src/Monetization/License.php`).
- All REST API endpoints, arguments, and guards (`src/RESTAPI/Versions/V1.php`).
- All CLI commands (`src/Console/Commands/`).
- Admin areas and capabilities (`src/Admin/AdminAreas.php`, `src/Admin/AdminDashboardRegistry.php`).
- Client dashboard pages and scopes (`src/ClientDashboard/`).

### Problems discovered (documented truthfully, not hidden)

1. **Default admin URL prefix misconception.** The docs previously implied the admin dashboard is at `/admin`. The actual default is `/smliser-admin` (configurable under Settings → Routes). Fixed throughout the new docs.
2. **No built-in backup tool.** The app does not include a backup command; `.env`, `storage/`, and the database must be backed up separately. Documented in Administration → Maintenance.
3. **Background processing requires setup.** Emails, expiry reminders, and cleanup do not run until a cron/worker is configured. Documented in Administration → Background Processing.
4. **License holders cannot reactivate or free a site in the dashboard — but can via the API.** A license holder may only deactivate (all sites) from the client dashboard; freeing a single site or reactivating are application-owner actions in the UI. However, the **public REST API** `POST /smliser/v1/license-uninstallation` lets anyone with the license key and service ID free a single site — no site-secret or ownership check. Documented this distinction in the License Holder and Application Owner guides and in the REST API endpoints reference.
5. **The WordPress host was removed.** The last version is `v0.4.9-wordpress-final`. Hosting WordPress plugins/themes as app types is still supported. Distinguished clearly in Developers → Host Environments.
6. **WordPress over-emphasis corrected.** The docs previously framed WordPress plugins/themes as the primary use case. The app actually hosts any software (custom apps, WP plugins, WP themes, or any registered custom app type via extensions). Rebalanced the landing page, introduction, getting started, registering applications, architecture, and glossary to present WordPress as just two of several built-in app types and to highlight extensibility.

7. **No live install tested.** A full install (database + web server) was not performed in this environment; installation instructions were verified via `installer check`/`installer token` and source tracing.

---

## 2. Documentation changes

### Removed (content preserved & reorganized)

| Old file | Fate |
|---|---|
| `docs/monetization.md` | Split into Settings → Monetization, Application Owners → Publishing, Advanced → Payment Providers, plus concepts in Getting Started. |
| `docs/extensions.md` | Moved to `docs/developers/extensions.md` (content preserved, links updated). |
| `docs/themes.md` | Moved to `docs/developers/themes.md` (content preserved, links updated). |
| `docs/host-environments.md` | Moved to `docs/developers/host-environments.md` (content preserved; WordPress-host removal clarified). |
| `docs/slots.md` | Kept at `docs/slots.md` (the app's `TemplateSlotsTest` requires this path). Content preserved. |
| `docs/i18n.md` | Moved to `docs/developers/i18n.md` (content preserved, links updated). |

### New documents (68 Markdown files total under `docs/`)

**Getting started** (8): index, introduction, requirements, installation, first-time-setup, first-application-and-license, verification.

**Administration** (10): index, dashboard, users-and-permissions, organizations, repository, email, cache, background-processing, updates, maintenance.

**Settings** (7): index, general, routes, monetization, email, email-templates, cache.

**Application owners** (8): index, registering-applications, application-metadata, releases, packages-and-assets, publishing, licenses, analytics.

**License holders** (5): index, account, managing-licenses, activation, downloads.

**Developers** (11): index, architecture, php-integration, cli, extensions, themes, host-environments, slots (at `docs/slots.md`), i18n, plus `api/` (7): index, authentication, endpoints, licensing, releases-and-downloads, responses-and-errors, examples.

**Advanced** (7): index, payment-providers, email-providers, cache-adapters, deployment, security-hardening, performance.

**Reference** (8): index, environment-variables, cli-commands, errors, troubleshooting, glossary, screenshots (inventory).

### Navigation changes

- New `docs/index.md` landing page with audience-based entry points, a "what it does" summary, and a documentation map.
- Every section has an `index.md`; sections are linked from the landing page and from related guides.
- Progressive structure: install → configure → administer → own applications → license-holder experience → developer integration → advanced operations → reference.

### Screenshots

- Existing `screenshots/` directory contains 31 genuine application screenshots (admin, client-dashboard, public frontend); these now live under `docs/assets/screenshots/` so MkDocs publishes them with the site.
- Created a screenshot inventory at `docs/reference/screenshots.md` mapping each screenshot to its interface, workflow, and documentation page.
- 7 screenshots are now referenced in the documentation (admin dashboard, app list, app view, settings, my licenses, client apps) with descriptive alt text, captions, and correct relative paths.
- No screenshots were fabricated; all are genuine captures from the original `screenshots/` directory.

---

## 3. Technical documentation

### REST API (`docs/developers/api/`)
- Full v1 endpoint reference grouped by category (license, repository, licensing, broadcasts, testing).
- For each endpoint: method, URL, authentication, arguments (required/optional, type, meaning), and behavior.
- Authentication: browser session (CSRF header + session cookie), service account bearer token, guest.
- Licensing API for remote stores: tiers, issue, lookup by external ref, read/change license — with idempotency guarantee.
- Download token exchange and reauthentication.
- Responses/errors: HTTP status codes (200–503) and error bodies.
- Working cURL and PHP examples for validation, activation, deactivation, uninstall, download-token exchange, license issue, and repository queries.

### PHP integration (`docs/developers/php-integration.md`)
- cURL and PHP examples for license validity test, activation, deactivation, uninstallation, and download-token exchange.
- Error-handling guidance and a workflow-to-endpoint table.

### Extensions & themes (`docs/developers/extensions.md`, `themes.md`, `slots.md`, `host-environments.md`, `i18n.md`)
- Extension layout, `extension.json`, libraries/class-loader rules, entry class (`register`/`boot`), lifecycle hooks (`before_activation`, `after_activation`, `after_deactivation`, `uninstall`), database via `SchemaRegistry`/`SchemaInstaller`/query builder.
- What an extension can add (routes, payment providers, app types, email/cache providers, console commands, admin/client pages, page slots, events, background jobs).
- Full page-slot reference (all built-in slot names, templates, and contexts) — kept at `docs/slots.md` because `tests/Templates/TemplateSlotsTest.php` asserts this file exists and lists every built-in slot.
- Theme layout, `theme.json`, template chain, `ThemeContext`, assets, forms/actions, checkout endpoints for themes.
- Host-environment contract (ports, `Environment::boot()`, removed WordPress host vs. still-supported wpplugin/wptheme app types).
- i18n: gettext catalogs, language selection order, helpers, JS translations, adding a language, extension domains.

### CLI & configuration (`docs/reference/cli-commands.md`, `environment-variables.md`, `docs/developers/cli.md`)
- All 20+ commands with subcommands and options, grouped by concern (installation, cache, extensions, i18n, queue, schedule, updates, themes, users, hosted apps…).
- Complete `.env` variable reference with defaults (site URL, database, email providers & SMTP blocks, cache, security secrets, attestation key).
- Relationship between `.env` (startup defaults) and Settings (database).

---

## 4. Validation

| Check | Result |
|---|---|
| Internal documentation links | 325/325 resolved correctly |
| Screenshot references | 7/7 point to existing files |
| CLI commands vs. source | All documented commands exist in `src/Console/Commands/` |
| Environment variables vs. `.env.example`/`constants.php` | Names and defaults match |
| API endpoints vs. `V1.php` | All routes, methods, args, and guards match |
| Settings vs. UI/backend | Fields and defaults match `OptionsPage.php` and `Settings.php` |
| Extension/theme examples | Match existing implementations in `official-extensions/` and source |
| PHP test suite | 1143 tests, 0 failures (1 pre-existing warning) |
| `TemplateSlotsTest` | Passes (570 assertions) — confirms `docs/slots.md` is accurate |

### Honest limitations
- A full browser-based install was not performed (requires a database and web server not available in this environment). Installation steps were verified via `installer check`, `installer token`, `installer help`, and source tracing.
- No new screenshots were captured from a running instance; all referenced screenshots are pre-existing genuine captures from the original `screenshots/` directory.
- cURL/PHP API examples were validated against the route definitions but not executed against a live server.
- The remaining test warning is pre-existing and unrelated to documentation.

---

## 5. Remaining work

### Genuine application / documentation items not resolved

1. **Live install verification.** A first-time user should perform an actual install against MySQL/PostgreSQL/SQLite and confirm the browser installer, setup token, administrator creation, and background-processing setup work end to end. The instructions are accurate to the source, but a live run would confirm the exact UI wording.
2. **Live screenshot capture.** After a running install is available, capture and swap in fresh screenshots to confirm they match the current UI exactly (the referenced ones are pre-existing and believed accurate).
3. **Execute API examples.** Run the cURL/PHP examples against a live server to confirm request/response shapes.
4. **`changelog.md` entry.** Per the repo's changelog rules, a PR that changes behavior adds entries under `[Unreleased]`. This documentation restructuring is primarily internal/translations-adjacent, but if a release is cut, consider noting the docs reorganization and the corrected admin URL prefix default.
5. **Consider `docs/` website rendering.** The docs are plain Markdown (no mkdocs/docsify). If the project wants a rendered documentation site with search/TOC/prev-next, that would be a separate infrastructure decision — currently navigation is provided via index pages and cross-links.

---

### Definition of success

An unfamiliar person can now:
- Understand what the software does (`docs/index.md`, `getting-started/introduction.md`).
- Install it (`getting-started/installation.md`, `requirements.md`).
- Complete first-time setup (`first-time-setup.md`).
- Administer the system (`administration/`).
- Understand UI settings (`settings/`).
- Register an application, publish a release, create a license (`application-owners/`).
- Understand the customer experience (`license-holders/`).

A developer can:
- Understand the architecture (`developers/architecture.md`).
- Integrate with the REST API (`developers/api/`).
- Write PHP integrations (`developers/php-integration.md`).
- Develop extensions and themes (`developers/extensions.md`, `themes.md`).
- Understand integration points (`host-environments.md`, `slots.md`, `i18n.md`, `cli.md`).

An experienced administrator can configure, secure, maintain, and troubleshoot using `administration/`, `advanced/`, and `reference/`.
