# Changelog

All notable changes to Smart License Server are listed here, newest first.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Changes waiting for a release go under **Unreleased**. When a version is
released, that section is renamed to the version and its date.

## [Unreleased]

### Added

- Extensions can opt in to loading during Maintenance mode with
  `"maintenance": true` in `extension.json`, so maintenance-safe extensions
  such as backup and restore keep working while the site is undergoing
  maintenance. Installation mode never loads extensions.
- Extensions can register their own capabilities and map them to admin
  dashboard pages and admin JSON actions. System administrators receive
  every extension capability automatically, and other roles can be granted
  them; admin pages and actions without a registered capability remain
  restricted to system administrators.
- Extensions can add scheduled tasks through `ScheduleRegistry`; their
  tasks run alongside the core schedules and disappear from the scheduler
  when the extension stops registering them.
- Durable offline-operation state (`OperationState`) lives in the root
  `.smliser/` control directory (`SMLISER_CONTROL_DIR`), outside `storage/`,
  so a full-root restore can keep its journal and maintenance flag. An
  active operation fails closed to Maintenance mode.
- `MaintenanceHandlers` lets maintenance-opted extensions register narrow
  web endpoints that answer during Maintenance mode, before the 503 page.
- `DetachedProcess` starts a background CLI child via `proc_open` without
  waiting, so long-running operations such as a restore can outlive the
  HTTP request that started them.

## [1.1.0] - 2026-12-30

### Added

- Monetization provider settings fields can declare HTML attributes with
  `attr`, including multi-select `select` fields that save an array of
  choices.
- The official Flutterwave and Paystack extensions let administrators choose
  which supported currencies buyers can pay in.

### Changed

- The FAQ section of a repository app's page is now shown as an accordion:
  each question expands to reveal its answer, making the page more compact and
  easier to scan. FAQ parsing is now unified across all app types (software
  from app.json, WordPress plugins from readme.txt) so every FAQ renders the
  same collapsible <details>/<summary> presentation.
- Official extensions (flutterwave, hello-dolly, make-it-snow, paypal,
  paystack, stripe) bumped to version 1.1.0. Each extension now ships a
  `screenshot.png` asset; make-it-snow's `image.png` was replaced by
  `screenshot.png`.
- Repository-relative links removed from official extension readmes so they
  render correctly on external platforms such as Packagist.

## [1.0.0] - 2026-12-26

### Added

- Hosted apps can be rated and reviewed. Signed-in users submit one review per
  app (rating, optional title and body) and can edit it; visitors can also
  review without an account when the new **Allow Guest Reviews** setting is on,
  identified only by a keyed hash of their email address. Reviews appear on
  the public app page, its listing card in the repository, the app's admin
  page and the app owner's client dashboard page, where owners can reply to or
  delete them. An app's average
  rating and rating counts feed its existing rating figures and the app
  analytics summary.
- Two settings under **Options → Reviews and ratings**: **Allow Guest Reviews**
  and **Moderate Reviews** (off by default, so new reviews are published
  immediately; when on, new and edited reviews wait for administrator
  approval). Administrators approve, reject and delete reviews from the app's
  admin page; approved reviews alone are public and count toward ratings.
- A new `hosted_apps.manage_reviews` capability (granted to app-work roles by
  default) lets app owners reply to and delete reviews of their apps.
- The public REST API lists an app's approved reviews at
  `GET <repository route>/{app_type}/{app_slug}/reviews`.
- A new **Reviews** page in the admin dashboard lists reviews from every app,
  with search, app type, status and page size filters, links to each app, and
  approve, reject and delete controls for roles that may manage reviews. The
  table now supports bulk actions: select reviews and approve, reject or
  delete them in one go.
- The review form on an app's page now uses a minimal rich-text editor
  (bold, italic and little else) for the review body. Styling lives on the
  theme; the editor comes from the bundled TinyMCE core asset. The HTML it
  produces is sanitized when submitted and displayed as HTML.
- The review form on an app's page is polished: sleeker title and content
  inputs, a clearer star picker and more spacious layout.
- Database migration (`SMLISER_DB_VER` 0.2.13) creates the `app_reviews`
  table; deleting an app removes its reviews.

### Changed

- Extension and theme update checks are cached in the installation state for
  12 hours, just like the core update check, so the scheduled check for
  marketplace updates no longer asks the update server about every installed
  module on each run. A user-initiated check (admin page or console) still
  asks the marketplace for a fresh result.

- The Modules page shows an "Update available" badge on each installed theme
  and extension card when the cached marketplace check reports a newer version,
  instead of only after clicking "Check for updates".

- The Tools > Updates page now lists theme and extension updates alongside the
  core update, drawn from the cached marketplace check. Clicking "Check now"
  refreshes the core, theme and extension checks together.

- The build now packages a separate `readme.md` (from `tools/build/stubs/`)
  instead of the repository's root `readme.md`. The packaged copy drops links
  to the `docs/` directory (not shipped in the archive) and the maintainer
  release sections, so it reads as an end-user installation guide instead of
  a developer reference.

- Each theme and extension listed on the Tools > Updates page has an "Update"
  button when a newer version is available. It posts to the module's update
  endpoint (admin/json/themes/update or admin/json/extensions/update) and
  reloads the page on success. Paid modules without saved license credentials
  report a warning directing the administrator to the Modules page.

- Diagnostic panels (the `<details>` blocks on the Tools > Updates, Site
  Health and other admin pages) now remember whether they are open or closed
  across page loads. A single shared script in globals.js persists each
  panel's state in sessionStorage, so no per-page toggle script is needed.

- The public repository's app page organizes its content into tabs
  (Description, Licenses, Screenshots, Changelog, Reviews & Ratings) switched
  with `?tab=`, defaulting to Description; each tab links directly to a section
  and the app sidebar stays on every tab.

- The official extensions are published at version 1.0.0. The payment
  provider extensions (Stripe, PayPal, Paystack, Flutterwave) describe
  themselves as official Smart License Server implementations of the
  providers' public APIs and carry a not-affiliated trademark disclaimer in
  their manifests and readmes; each provider name refers only to the
  payment service the extension connects to. Stripe, PayPal, Paystack and
  Flutterwave are trademarks of their owners.
- The official Admin Greeting extension is now named Dashboard Greeting
  (slug `dashboard-greeting`). It no longer adds the public
  `/admin-greeting/hello` page; it only shows the time-aware, animated
  greeting in the admin dashboard's top menu.
- The Make it Snow extension adapts its snowflakes to light and dark themes
  and varies their shapes, sizes, glow, sway and drift for a more natural
  presentation.

### Upgrade notes

- Installations that tried the pre-release official extensions (for example
  Flutterwave 2.1.0) should reinstall the 1.0.0 packages with `--replace`;
  the public versions start at 1.0.0. Paystack 1.0.0 requires Smart License
  Server 0.6.2 or later, the version its provider contract arrived in.
- Installations with `admin-greeting` installed should install
  `dashboard-greeting`, enable it and remove `admin-greeting`: the extension
  slug changed with the rename.

## [0.6.2] - 2026-12-19

### Changed

- The "Active Installs" figure (on the client dashboard's app page, the admin
  app page and the admin dashboard) is redefined. An app that is licensed (has
  one or more licenses) now counts the distinct sites activated on its
  in-force licenses; an app without licenses counts the distinct installations
  that checked in for an update or app info over the last 30 days, and a
  download is not counted as activity. Before, it counted every unique
  IP + user agent that touched any repository endpoint in the window, so
  routine update checks, one-time downloads and one installation hitting the
  API repeatedly were all mixed together, and the admin dashboard's per-type
  numbers did not add up to its total.
- License documents downloaded or attached to emails are now named after the
  app the license is issued to (for example, `Acme-Forms-license.txt`).
  Licenses not yet issued to an app keep the
  `license-document-{id}.txt` name.
- The admin dashboard's theme toggle moved from the top bar to Settings >
  General settings, where System, Light and Dark are chosen and saved
  immediately.
- Stripe payments and one-time PayPal payments now pay inline in a panel on
  the checkout page, while PayPal subscriptions continue on PayPal's approval
  page. Closing the payment panel records the payment as abandoned.
- The checkout filters payment methods by the currency the buyer chooses and
  shows that currency's price; currencies no payment method charges are
  disabled.
- The tier editor's price currency field is now a dropdown of ISO 4217
  currencies instead of a free-text code field.
- The official extensions formerly named `example-greeter`, its add-on,
  `example-notes` and `example-markdown` are now named Admin Greeting,
  Make it Snow, Hello Dolly and Markdown.
- The Make it Snow extension now adds a reduced-motion-aware snow effect to
  themed frontend pages; the Admin Greeting extension has animated dashboard
  greeting backgrounds.
- Administrators can delete any purchase from **Licenses → Purchases**,
  completed ones included, to prune old records. Deleting removes the purchase,
  its history and its receipt; the license it issued is kept and keeps working,
  no payment is cancelled or refunded, and the buyer is not told.

### Added

- The official Admin Greeting extension adds a localized, time-aware greeting
  for the current user to the admin dashboard's top menu.
- The official Hello Dolly extension adds rotating quotes to the admin and
  client dashboard top menus, with the admin rotation fed by its protected
  JSON endpoint.
- Stripe and PayPal payment extensions support hosted checkout,
  recurring billing, server-side payment verification, subscription
  cancellation and signed payment webhooks.
- Administrators can set a default reply-to address for outgoing email; otherwise replies go to the sender.
- Extensions can contribute content to named page slots throughout the admin dashboard, public pages and client dashboard. Slot names follow the template path plus a position name, and the full list with each location and context is in `docs/slots.md`.
- Pricing tiers are no longer tied to one payment provider. A tier holds the license it issues (term, sites, features) and its prices, one per currency; its checkout page lists every way to pay the seller offers, and the buyer chooses a provider and a currency.
- Free tiers: signed-in buyers with a verified email address get a license at no cost, once per account. A free tier with a short term works as a trial.
- Tiers can have a start date: licenses issued before it start on that date, for launches and pre-sales.
- Recurring tiers renew automatically through providers that support subscriptions. Buyers can stop automatic renewal from **My licenses**; the license then runs to its end.
- Buyers can renew a license by hand from **My licenses**: once paid, the same license is extended by one term.
- Every purchase has its own page that buyers can return to, to check a pending payment, send a receipt, or download their license. Signed-in buyers find their purchases in **My purchases**; a guest's purchase opens only in the browser that started it.
- Administrators review purchases in **Licenses → Purchases**: check a payment with the provider, confirm it with a note on how it was verified, reject it with a reason emailed to the buyer, add notes, and delete purchases. App owners see their apps' sales from **Apps → Monetization**.
- Licenses from sales are emailed to the buyer with a license document and temporary download links; small locally stored app ZIPs are attached. Delivery needs a running background worker.
- Guest buyers can create an account after their license is issued.
- A tier can be sold through a remote store: tick **Remote store** and choose the service account the store signs in with (an active account of the app's owner that may work on the app). The checkout page shows the store's link and price.
- Payment instructions for manual payment are given once per app, in the app's new **Payment settings** (admin and client dashboards). A tier that needs different instructions ticks "Use different payment instructions for this tier". Apps without instructions use the site-wide default from **Settings → Monetization**.
- For extension developers: a payment provider can ask for settings once per app (`AppSettingsProviderInterface`); offer fields can depend on a checkbox (`depends_on`).
- Payment providers receive webhooks at `/smliser/v1/monetization/webhooks/<provider>`. A webhook delivered twice changes the license once, and a refund revokes the license.
- Flutterwave sample extension 2.0.0: pay in an inline Flutterwave window, one-time and recurring tiers (through Flutterwave payment plans), renewals, refunds and cancellations through webhooks, and stopping automatic renewal.
- Installed themes and extensions can now be managed from their module cards, including automatic updates and securely saved premium marketplace credentials.
- Administrators can independently hide an app from public repository pages and the public REST API (details and listings) without interrupting its release/update API.
- Ways to pay show their icon and a short description on the checkout page, in both tier editors and in **Settings → Monetization**.
- For extension developers: `URLManager::extensions_url()` gives the public URL of an extension's published `assets/` files.

### Fixed

- A public app download was counted twice in the download analytics, so the
  total and per-day download figures ran about double. Each download is now
  counted once.
- Missing enabled extensions are removed from the enabled list, missing active
  themes reset to the default theme, and module failures are rethrown when the
  environment mode is Development.
- The admin queue monitor now paginates queued and completed jobs, so older records beyond the first 25 can be reviewed.
- Administrators can choose how many days of completed jobs to keep when manually purging the queue.
- Tier features entered on separate lines are saved as separate features.
- The admin app monetization page was cramped and its tier form was cut off. It now lists tiers as cards and edits them in a dialog, with ways to pay, the app's payment settings and a "For sale" switch beside them.
- Form errors from the server now point at the field they are about.
- Saving a license from the client dashboard no longer moves its start and end to midnight UTC: a date left unchanged keeps its exact time, and a new date keeps the time of day. The date fields show days in the site's timezone.
- A tier's "Licenses start" date begins at midnight in the site's timezone, not midnight UTC, so licenses bought before a launch start on the launch day wherever the site is.
- License features entered on separate lines in the client dashboard are saved as separate features.
- The queue worker (`smliser queue work`) now notices when an extension is enabled, disabled, installed over or removed, or another theme is activated or replaced. It exits with code 75 so systemd or supervisord starts it again on the new code; before, it kept running the old code until restarted by hand.
- A successful theme or extension update (from the Tools > Updates page, the Modules page, or `smliser module update`) invalidates the cached marketplace check, so the next page load no longer shows a stale "update available" badge for the updated module.

### Changed

- The price and license terms a buyer sees when checkout starts are kept for that purchase, even if the tier changes before the payment is confirmed.
- On a recurring tier's checkout page, each way to pay says whether it renews automatically or is paid one term at a time; the license term says "renews automatically" only when every way to pay does.
- Manual payment uses the same checkout page as other providers; existing `/purchase/<tier>` links redirect to `/checkout/<tier>`.
- The admin repository, license and purchase listings now share consistent filter controls, and purchase details use the same overview layout as apps and licenses.
- License keys are no longer shown in email bodies or on the checkout page; they are in the attached license document.
- The tier editors list ways to pay by provider only. Service accounts are no longer listed as providers; a provider that is not set up yet says why.
- Features (on tiers and licenses, in both dashboards) are edited as a list of chips: press Enter or type a comma to add one, so it is always clear where one feature ends. The admin license form no longer shows them comma-separated.
- In the client dashboard tier form, **Add a currency** adds price rows without saving first, and a way to pay's fields show only while it is ticked.

### Security

- A payment issues a license only after the provider confirms it server to server (or through a signed webhook); what the browser sends is only used to find the payment.
- The amount and currency paid must match the price quoted at checkout; a payment that does not match stays pending for an administrator.
- A payment reference can issue only one license, and each purchase issues at most one.

### Upgrade notes

- Database versions 0.2.10 to 0.2.12 run on update. Back up the database first.
  - 0.2.10 adds public-listing visibility to hosted apps; existing apps stay listed.
  - 0.2.11 adds the purchase ledger and moves manual purchase requests and their notes into it.
  - 0.2.12 moves pricing tiers to the new model: each tier's provider becomes one of its ways to pay, and its price is read from the old provider settings. **A tier whose price cannot be read is not for sale until a price is added: check every tier after updating.**
- Payment provider extensions must be updated to the new provider contract, described in `docs/monetization.md`.
- On-site payment provider extensions must now implement `get_icon()` and `get_description()`, and `WebhookProviderInterface` is renamed `PaymentWebhookInterface` (it is for payment notifications only; other webhooks use their own route). Example Pay 1.1.0 is updated.
- Flutterwave 2.1.0 loads its checkout script from its published assets (`/extensions/flutterwave/checkout.js`) instead of the `/flutterwave/checkout.js` route.
- Flutterwave extension 2.0.0 requires Smart License Server 0.6.2. Set its public key, secret key and webhook hash in **Admin → Settings → Monetization → Flutterwave**, and point the Flutterwave webhook at `/smliser/v1/monetization/webhooks/flutterwave`. Subscriptions started with Flutterwave 1.x are not renewed automatically; those buyers renew by hand.

## [0.6.1] - 2026-12-07

### Added

- **Install shell completion and track interactive commands.** Run `smliser completion install` to install completion for the detected bash, zsh or fish shell for the current user. In the interactive console, the terminal title shows the command and subcommand while they run.
- **Sell through payment platforms with an extension.** An extension can now add a payment provider with a hosted checkout and webhooks. Each tier it sells gets a buy link (`/checkout/<tier>`) that sends the buyer to the provider's payment page, and the provider's webhooks (`POST /smliser/v1/monetization/webhooks/<provider>`) report purchases, renewals, refunds and cancellations. The server issues the license, extends it, revokes it after a refund or lets it run out after a cancellation, once per sale even when a notification arrives twice. Extensions can react to each change. A working example, `official-extensions/example-pay`, shows how.
- **Guides for extension and theme authors.** `docs/monetization.md`, `docs/extensions.md` and `docs/themes.md` explain how selling works, how to write a payment provider or an extension, and how to build a site theme. They are not part of the release download.
- **Sell your apps from the client dashboard.** Apps > Monetization lists your apps and whether each is for sale. For each app you can add, edit and delete pricing tiers (term, sites per license, features), choose the payment provider the site administrator set up to sell each tier, and start or stop selling. Stopping a sale never stops the licenses already sold. The app page links to it as "Manage pricing".
- **Manage your apps' licenses from the client dashboard.** App licenses now lets you issue a license by hand (a reviewer, a partner or a replacement), edit its licensee, site limit, dates and features, revoke it for good and delete it. What you see follows your role: a License Manager issues, edits and revokes but cannot delete; organization Viewers and Analysts only look.
- **Extensions can ship Composer libraries without conflicts.** An extension keeps its libraries in `vendor/` (built by Composer) with a `composer.json`, and the app loads them. Each library loads once: the app's copy when the app ships it, otherwise the copy of the first extension that loads it, and only when its version fits what every extension asks for. An extension whose libraries cannot load beside the app's or the enabled extensions' is refused when it is installed, updated or enabled, with a message naming the library and the versions, not with a fatal error on a later page. An enabled extension whose libraries stop fitting (for example after an app update) shows as "Not loading", with the reason, in Admin → Modules and in the system health report. See "Libraries" in `docs/extensions.md` and the new `official-extensions/markdown`.
- **Extension lifecycle hooks.** An extension can now run code once when it is enabled (before, to refuse it, and after, to set itself up), once after it is disabled, and once when it is removed, before its files are deleted, to drop its tables and delete its settings. If an extension refuses or fails to set itself up, it stays disabled and the admin sees why. If its uninstall step fails, nothing is removed, so the admin can try again. The hooks run from Admin → Modules and from `smliser extension enable|disable|remove`. Extensions without hooks behave as before. See "Lifecycle hooks" in `docs/extensions.md`.
- **Extensions can own database tables.** An extension registers its table definitions with the app's schema registry, creates them when it is enabled and drops them when it is removed. Its tables work on every database the app supports, and the system health report checks them like the app's own. Core tables cannot be claimed, created or dropped by an extension. `docs/extensions.md` recommends that every extension query its tables through the app's query builder, never with hand-written SQL.
- **Platform roles for the admin dashboard.** Besides the system administrator, three built-in roles now open the admin dashboard, each only to its own areas:
  - **Security Administrator**: the Accounts area (users, service accounts, owners, organizations, roles).
  - **Repository Administrator** (new): every owner's apps, their monetization and licenses, purchase reviews and broadcasts.
  - **Support Agent** (new): sees every owner's apps, licenses and accounts; frees licensed sites, changes a license's status and reviews purchase requests; deletes and edits nothing else.

  Settings, Modules, Tools and Updates stay the system administrator's. These roles work only outside organizations: no organization role reaches the admin dashboard. A page a role cannot use is left out of its menu and answers "You do not have access to this page." After signing in, these roles go to the admin dashboard, and the client dashboard shows them the "Admin" link.

### Changed

- **PHP CLI discovery works in web runtimes with process functions disabled.** The server now separates PHP CLI lookup from web-runtime identification, keeps executable resolution on the filesystem, and distinguishes verified, unverified and missing PHP binaries. Background cron and worker commands explicitly request the CLI executable.
- **Smaller downloads.** The release archive leaves out what an installation never uses: the translation source files (`.po`, `.mo`, `.pot`; the app reads the compiled `.l10n.php` catalogs), the older icon-font formats (every supported browser loads `woff2`), and the tests, documentation and version-control folders of the bundled libraries. The archive is roughly a third smaller, which helps on slow connections and hosts with upload limits.
- **Built-in roles now take their permissions from the application, not the database.** Their permissions are defined in the code and read from there on every request, so every installation gets the corrected roles with the update, and no stored copy can fall out of step. Only custom roles keep their permissions in the database. The built-in roles stay locked in the role editor, as before.
- **The app loads every extension class.** An extension that registers a class loader of its own is left out of the request, with the reason logged. One that still loads its own `vendor/autoload.php` keeps working: its class loader is removed after the extension registers, and a notice is logged.
- An extension's namespace can no longer overlap one the app's libraries use, and its libraries can no longer declare a class the app already loads.

### Fixed

- Creating a user, service account or other account from the admin Accounts area without an ID no longer fails with an internal error.
- **Built-in roles can do the work they are named for.** A review of every built-in role against what each page and API call actually checks:
  - **Application Manager** can now replace and delete app images and files (artifacts), download app packages, and see the apps' downloads and statistics. Before, it could upload a file but not replace one, so publishing a release from CI failed with "403: The provided credentials do not grant access to this resource" on the second release.
  - **Resource Administrator** can now replace and delete app images and files, and delete or deactivate monetization and licenses like the resource owner.
  - **License Manager** can now remove pricing tiers and see the apps whose licenses it manages.
  - **Security Administrator** now has every security permission: it could create users, owners and service accounts but not view, change or delete them, nor assign roles.
  - **Resource Owner** and **Organization Administrator** now also hold the two monetization permissions only the system administrator had (deleting monetization, deactivating licenses).
- A custom role that still listed a permission the application no longer has lost all its permissions when loaded. It now keeps the rest.
- App licenses in the client dashboard showed no licenses and no apps to filter by: the list did not recognise the owner's own apps.

### Security

- Updated the HTML sanitizer library (symfony/html-sanitizer 8.1.13) for CVE-2026-133756: a meta refresh URL whose delay is followed by a vertical tab or a Unicode space could slip past the sanitizer. Also updated symfony/serializer, used by the passkey library, to 8.1.13 (CVE-2026-133761, CVE-2026-133752).
- Revoking a license from the admin dashboard now needs the "Revoke licenses" permission, as it already did through the REST API.
- Only a system administrator can give platform administration rights (the system administrator role, or any role with admin capabilities, including a custom one), and only a system administrator can change or delete an account that has them. A security administrator manages every other account and role.

### Upgrade notes

- Database version 0.2.9 removes the stored permissions of the built-in roles (they now come from the application), marks them as built-in, and adds any built-in role an installation is missing. Custom roles and every role assignment are kept. The migration can be reverted: it puts the stored permissions back exactly as they were.
- No action is needed: service accounts and members holding a built-in role get the corrected permissions as soon as the update finishes.
- Extension authors: stop loading `vendor/autoload.php` and ship a `composer.json` listing your libraries (see "Libraries" in `docs/extensions.md`). Until the Smliser Official Marketplace extension is updated, it keeps working and logs a notice on each request.
- The compiled extension class map is cached in `storage/.cache/extension-autoload/`; the web server must be able to write there, or it is compiled again on every request.

## [0.6.0] - 2026-12-06

The first release of the standalone edition: Smart License Server now runs on
its own, without WordPress. Everything since 0.4.9 is listed here, including
what was in the 0.5.0 pre-release that ran only on the project's own servers.

### Added

- **Site Logo** setting (Settings → General, beside the favicon): upload a PNG or JPEG (up to 1 MB, 32–2048 pixels per side, square works best). Authenticator apps that show pictures (such as FreeOTP and 2FAS) now show this logo beside the site's sign-in codes, instead of a picture they pick themselves from the site name. Without a logo, an uploaded PNG favicon is used; with neither, no picture is sent. Nothing to migrate: the logo is a new setting, empty until you upload one.
- **Publishing from CI:** REST API routes to publish packages and artifacts, and a GitHub Actions workflow that publishes signed releases to the live server.
- **Public pages:** a downloads page for each hosted app, and an XML sitemap at `/sitemap.xml` with pages and one sitemap per app type. Browsers see a readable version.
- **App health report** on app pages in the admin and client dashboards. It lists problems in the app's stored files, from most to least serious, each with how to fix it, and never blocks an upload. It reports:
  - a missing app folder, main package (ZIP) or app.json, and a package that cannot be opened;
  - a missing required document (readme.txt for plugins, style.css for themes, readme.md for software);
  - a missing version, or a package whose readme.txt, plugin header, style.css or app.json states a different version;
  - a missing attestation, one that names another app, one whose checksum no longer matches the package, one signed with an older key, and a missing or invalid signing key;
  - artifacts that don't match their `.sha256` checksums files, and checksums or signatures without the file they cover;
  - a missing icon.
- **App activity log:** each app records who did what to it, and through which channel (REST API, dashboard or command line):
  - app creation, new versions and edits to the app's details;
  - status, owner and slug changes, including ownership transfers;
  - images uploaded or deleted;
  - artifacts uploaded, replaced, renamed or deleted.

  The admin app page shows the 50 newest entries in a new **Activity** panel. The log is stored as `activity.log` in the app's folder and keeps the newest 500 entries.
- The admin app page shows the app's figures (downloads, licenses and so on).
- Custom hosted app types can edit their icons, cover and screenshots.
- Paid apps download by exchanging a license for a 10-minute download token.
- Service account API keys can be limited to some of their owner's apps, from the service account's edit page in Access control. A limited key answers "not found" for any other app and cannot create new apps. With no app ticked, a key works as before.
- **Service account API keys can be regenerated and revoked** from the service account's edit page (Accounts → Service Accounts), from the service accounts list and from the accounts overview. A new key is shown once, with copy and download buttons, and the old key stops working at once. A revoked key stops working until a new one is issued; the account, its role and its app limits stay as they are. The key keeps its identifier, so the account's avatar and history are unchanged.
- New two-factor recovery codes are shown in a modal with copy and download buttons.
- **Binary File Cache:** a persistent cache kept in one file in the cache directory (`smliser-cache.bin`), with no PHP extension needed. It reads and writes in a few microseconds, far faster than the SQLite cache, and a damaged cache file never returns wrong data. Choose it on the admin cache page or with `php smliser cache use-adapter binaryfile`. Keep the cache directory on a local disk.
- Settings are grouped in sections, with date and time format options, including custom formats.
- The email template editor is available in the admin.
- Console: Tab completion, shell completion scripts and help to enable them in your shell. Shell history is appended instead of replaced.
- Extensions can add routes and console commands. The sample extensions were renamed and their guide fixed.
- Marketplace: paid modules ask for a license key; previews open in a modal with tabs and a sanitized description.
- The readme documents installation, release files and download URLs, building a release, and configuration (`.env` and admin settings).

### Changed

- **The single-file installer (`setup.php`) is now a small download (about 60 KB instead of 14 MB).** Some web application firewalls blocked the old one as malware, because the whole application was packed inside a PHP file. It now carries only the release's public keys. When you open it (or run it with `php setup.php`), it downloads the application from the update server and unpacks it only if its signature matches one of those keys and the download matches its signed checksum. Every problem is reported in the browser and in the console: the server can't be reached, the version isn't published, the download is damaged, or the signature doesn't match. Hosts that block outgoing connections can upload the release's `.zip`, `.sha256` and `.sha256.sig` next to `setup.php` instead, or pass `--package=<zip>` in the console.
- The admin accent colour is a calmer, deeper blue that sits better with the grey palette, in light and dark mode.
- Site Favicon setting: the preview, "Upload Favicon" and "Use Default Favicon" now sit together in one compact box, with the two buttons stacked instead of wrapping awkwardly.
- Parts of the app now come from separate Callismart libraries, installed by Composer. Settings, stored data and pages are unchanged, and nothing needs migrating:
  - the cache layer: `callismart/cache`;
  - sending email: `callismart/mail`;
  - background work (the job queue, scheduled tasks, the queue worker and the cron runner): `callismart/background`. Queued and failed jobs, task history and heartbeats are kept;
  - translations: `callismart/i18n`. Languages, translation files, the language picker and the `smliser i18n` commands work as before.
- New installations use the binary file cache by default instead of the in-memory cache, so password-reset and two-factor tokens and brute-force counters survive between requests from the start. The installer tests the cache directory first; if it cannot hold the cache file, the in-memory cache stays in use and the installer says so. Because the binary file cache is always available, the installer no longer warns that no persistent cache exists. Existing sites keep the cache they use now.
- Email provider secrets are kept in `.env` instead of the database.
- Publishing an app asks only for its name, version, author, owner and package. Everything else is set on the edit page. WordPress plugins and themes take their version from the package, so they are not asked for one.
- Uploaded packages get one top folder named after the app slug.
- On the client dashboard's app page, the app.json editor is the only manifest control. The separate "Drop an app.json file here" field is gone (it remains for browsers without JavaScript); import a file with the editor's Import button or by dropping it on the editor.
- The admin has a refreshed look, rebuilt modules pages, and menus that open their submenus.
- Schedule descriptions are translated, and interval schedules read "Every 15 minutes" instead of "Every 900 seconds".
- The app requires the PHP extensions it really uses. The pcntl and OPcache extensions are checked only where they are needed, and the installer checks the database you chose.
- Release file names no longer include the build target or "standalone".
- The official marketplace extension moved to its own repository.
- The admin license page is laid out like the admin app page: key figures (sites used, valid until, recent activity with its trend, last verification, distinct clients, log entries), the license's newest log entries with a link to its full log, activity by kind, the activated sites, checks that explain why a license can't be used (or expires soon), the key and service ID, the licensed app and the license record.
- The license activity log (Licenses → Activity Logs) has the same look, with filters for license ID, event, search text (website, IP address, user agent, comment) and a date range, event chips with counts, a page-size choice (10, 20, 50 or 100), sortable columns (date, event, license, website, IP address, duration) and pages. Each entry links to its license, and links from a license open its log already filtered.
- The accounts overview (Accounts → Accounts overview) is now a page you can act on, laid out like the admin app page: buttons to add a user, service account or organization; key figures that open the lists behind them; a "Needs attention" list (service accounts without a key, keys never used or unused for 90 days, suspended or disabled accounts, records that point to deleted accounts), each with a button to the accounts concerned; the newest service accounts with buttons to regenerate or revoke their keys; the newest users; key, status and data-integrity summaries.
- The users, service accounts, resource owners and organizations lists have the same look: search, a status filter with counts, a page-size choice and pages (the old status links did not filter anything). Service accounts can also be filtered by key: no key, never used, or unused for 90 days, and show their owner, key state and last use. Buttons use the dashboard colors, and on phones each row becomes a card instead of a table that ran off the screen.
- The account edit pages use the dashboard's buttons, and their titles ("Edit user", "Add service account", ...) are translated.

### Removed

- The WordPress host environment: Smart License Server now runs only as a standalone application. Hosting WordPress plugins and themes as app types is still a core feature. The last version with the WordPress host is tag `v0.4.9-wordpress-final`.

### Fixed

- The "open the authenticator app" link on the account security page did nothing: its address was emptied when the page was built. It now opens the authenticator app on the same device.
- **Passkeys no longer hang.** Signing in with a passkey, or adding one on the account security page, now says what is happening ("Waiting for your passkey…") and offers a Cancel button. If the browser never answers, the attempt stops on its own with an explanation, and the button works again.
- Browsers that can't use passkeys (too old, or a page not served over HTTPS) now say so on the sign-in page and the security page, instead of hiding the passkey option without a word. On a device with no built-in passkey, the sign-in page says a phone or security key still works.
- Passkey errors are explained in the visitor's language, instead of the browser's technical English messages.
- The sign-in form, and the other account forms, stop waiting after 30 seconds if the server doesn't answer, and say so, instead of leaving the button spinning.
- **Admin on phones:** the top bar no longer pushes the page wider than the screen in languages with longer labels, such as Arabic. On narrow screens its links (Client Dashboard, Home, Logout) show only their icons, named by a tooltip and still read out by screen readers. In right-to-left languages the menu now slides in from the right, next to its button.
- The "Download Key" and "Copy Key" buttons in the new API key window now match in size and style, with icons, and "Copy Key" turns green while it shows "Copied!".
- Pop-up windows in the admin follow the light or dark theme picked in the admin, so text no longer disappears on a white window in dark mode.
- **Admin sidebar, collapsed to icons:** pointing at or tabbing to an icon now shows the menu's pages in a flyout beside it, headed by the menu's name, or the page's name for a menu without subpages. An arrow on the flyout points at the icon that opened it. Before, the subpages could not be reached at all while collapsed, and screen readers heard the icons as unnamed links.
- **Admin sidebar on phones:** the menu button says whether the menu is open, opening it moves focus into the menu, and Escape closes it. A closed menu (and a closed group of subpages) is no longer reachable with the Tab key or read out by screen readers. The menu no longer breaks into a narrow column of wrapped text when the sidebar was left collapsed on a computer.
- The collapse button says whether the sidebar is expanded, and Space opens and closes a group of subpages like Enter does.
- Admin menus without a page of their own (Tools, Modules) listed their first page twice in the sidebar: "Tools" and "Schedules" opened the same page, as did "Modules" and "Themes". Each is now listed once.
- An unknown admin page address, such as `/smliser-admin/tools/anything`, showed the menu's first page instead of "Page not found". It now answers 404.
- The breadcrumb on every Tools page started with "Schedules" instead of "Tools".
- Settings pages repeated every settings page as buttons in their header. The header now only switches between the current page's own sections (email providers and templates, cache adapters and statistics), and the breadcrumb starts with "Settings".
- The license activity log ignored the license filter, so "View logs" from a license showed every license's entries.
- The admin license page showed some untranslated text.
- The "1 of 5 items" and "Page 1 of 2" lines under admin lists are translated.
- Every email failed on a site whose address is an IP address, `localhost` or a name without a dot (local development, `php smliser server`, intranets): the default sender `smliser@<host>` was not a valid address. Such sites now send from `smliser@[127.0.0.1]` or `smliser@localhost.localdomain` until you set a sender under **Settings → Email**.
- The client dashboard's apps pages failed with an error.
- An upload larger than the server accepts (PHP's `post_max_size`) now fails with "413 Payload Too Large" and a message that names the limit, on every route: the dashboards, the REST API and forms. Before, PHP silently dropped the body and the request failed with a misleading error, such as a missing security token or a missing field. A single file over `upload_max_filesize` in a PUT, PATCH or DELETE request also gets a message that names the limit.
- A new software app (or another type that does not carry its version in its package) was saved without a version, and the edit page then refused to set one without a new package. Publishing now asks for the version, and an app that has none can be given one once without a new package.
- Background work:
  - Background runs no longer delete their lock file when they finish. Deleting it could let two runs, from cron and the cron URL for example, run at the same time.
  - On SQLite, two workers could claim the same queued job; a claim now checks the job is still waiting.
  - A queued job whose class no longer exists, after an extension was removed for example, broke the Queue Monitor. The worker now fails that job with a clear error instead.
  - A job that returned a single value (a number or a text) showed an empty result in the Queue Monitor.
  - Dates of queued jobs are always stored in UTC, even when PHP's default time zone is not UTC.
- Counters stored in APCu or Memcached (such as rate limits) now start from their initial value the first time they are counted. APCu ignored the initial value and Memcached returned it without counting.
- A scripted `installer run` stopped at the administrator step when the server could not confirm that the email domain receives mail (for example without DNS, in a container build). Without a terminal to answer, the installer now warns and keeps the address. The new `--skip-email-check` option skips the check.
- `update finish` records the code copied to the server.
- In an installed (built) application, `smliser i18n make-pot` looked for the sources in a `src` folder that only exists in a copy of the repository, so it left most strings out of the template. It now finds them in either place.
- The app.json editor on the client dashboard follows the dashboard theme you chose in Settings, not only the system's light or dark mode, and switches with it.
- On phones, the client dashboard's bottom bar spreads its buttons evenly across the screen, and page content no longer shows through it.

### Security

- Renaming an app's slug now checks that the person making the change owns the app.
- The console refuses to run as root unless explicitly allowed.

### Upgrade notes

- Updating from 0.4.9 runs two migrations; both can be reverted:
  - email provider secrets move from the database to `.env`. If `.env` cannot be written, they stay in the database (the error log says so) until you make it writable and save the provider settings again;
  - database version 0.2.8 adds the `service_account_apps` table.
- Extensions: the translation classes are now `Callismart\I18n\*` (for example `Callismart\I18n\I18n::add_text_domain()`). The old `SmartLicenseServer\I18n\*` names still work. `TranslatorInterface::DEFAULT_DOMAIN` is gone: use `SmartLicenseServer\I18n\TextDomain::DOMAIN`, or leave the domain out. A host that binds its own translator should build it with `TextDomain::translator()`.

## [0.4.9] - 2026-11-28

### Added

- The whole interface is translatable, with complete translations in Arabic, German, Spanish, French, Italian, Brazilian Portuguese, Russian and Simplified Chinese. The web and console installers have a language picker.
- Client dashboard:
  - full management of the owner's hosted apps;
  - app owners manage the licenses issued for their apps: details, filters, freeing sites;
  - license holders can deactivate their license;
  - app ownership transfers to another user or organization;
  - account features (profile, email and password changes, sessions, data export, account deletion);
  - a Settings page with Language and Theme tabs;
  - separate personal and organization contexts.
- Organization admins can change the organization avatar.
- Two-factor authentication with email codes, authenticator apps (TOTP) and passkeys, with an MFA reset email and security notice emails.
- Security event log, and limits on signup and password reset attempts.
- Sign-in uses the email address instead of the username.
- Reversible database migrations.
- A page that lists the public release signing key.
- A site favicon setting.
- `cache ttl` console command for the default cache lifetime.
- Diagnostics for installed extensions and themes, and more detailed background processing health checks.
- Sample marketplace extensions that show dependencies.
- Pages built from readme files get styling and code copy buttons.
- A development server command, with several workers and a `--daemon` option, and a dev container setup.

### Changed

- REST route arguments are enforced in the standalone environment.

### Fixed

- Removing an active domain from a license returned 404.
- Records whose app is missing now fail closed: only a system admin can reach them.

## [0.4.8] - 2026-10-31

### Added

- Extensions and modules: install, enable and update them, with a marketplace of official extensions and themes and attested marketplace artifacts.
- The production update server URL is set at build time.
- Redesigned diagnostics and health report pages.
- Search modules and themes by name, slug or author.
- A structured theme upload form.

### Fixed

- Overdue scheduled tasks are evaluated from their first scheduled time.

## [0.4.7] - 2026-10-29

### Added

- Theming support, with new sign-in pages.
- Repository visibility control for hosted apps, plugins and themes.
- Admin pages for apps, WordPress plugins and WordPress themes, with upload and detail views.
- Organization management pages, with role filtering.
- Purchase request notes, with receipt uploads, a document viewer, PDF previews, receipt retention and bulk delete.
- Email verification for new accounts.
- Service account keyrings.
- `diagnose` console command (site health checks and site probing), `user` console command, and a maintenance API.
- Host resource monitoring.
- Licensing: new activation and monetization features.

### Changed

- All hosted app types share one app storage.
- The queue worker stops gracefully on signals.

### Removed

- The WooCommerce monetization provider.

### Security

- Deleting users or changing their roles cannot lock out the last administrator.
- CLI commands go through the security guard.

### Upgrade notes

- A migration clears broken app links and flattens theme authors.

## [0.4.6] - 2026-10-19

### Added

- `server` console command to run the app on PHP's built-in web server.
- Database migrations run through a migration registry during updates.
- Hosted app files are kept in a dedicated app storage. App slugs can be renamed.
- Admin repository browser.
- User agent parsing for logs, and a User-Agent header on outgoing requests.

### Changed

- `.env` values are mirrored into `$_ENV` and `$_SERVER`.
- CSRF and session cookies are marked secure where possible.

### Fixed

- Background task lock files are deleted when tasks finish.
- The app search API URL.
- Console commands for hosted apps check that you are signed in.

## [0.4.4] - 2026-10-13

### Added

- Background processing with cron support.
- Update notifications by email.
- Detection of code changed on the server.

### Fixed

- The password reset link points to the sign-in page.

## [0.4.0] - 2026-10-10

The largest release: the plugin was rebuilt into an application that also runs standalone.

### Added

- Standalone application: web installer and single-file setup, console installer with preflight checks, signed releases (Ed25519) with a release manifest, and an updater with progress reporting.
- Accounts and access control: users, organizations with members, service accounts with API keys, resource owners, roles and capabilities with a role builder.
- Sign-in, sign-up, password reset, sessions with "remember me", and CSRF protection.
- Client dashboard for users and app owners.
- Interactive console (`smliser`) with settings, cache, queue and `whoami` commands, and shell history.
- Versioned REST API (v1) for hosted apps, licenses, plugins and themes, with browsable API documentation.
- Hosted app artifacts: upload, rename, download and delete extra release files.
- Custom hosted software, edited through an `app.json` editor, with FAQ sections, distribution licenses and screenshots.
- Email: provider settings (SMTP and API providers) and email templates.
- Cache API with several adapters (APCu, SQLite, runtime and others), cache statistics and a default TTL.
- Background jobs and a task scheduler.
- Unified Settings API, site health checks, dismissible admin notices and view transitions.
- Analytics page, drag-and-drop uploads, fullscreen image previews, and Shift+click selection in tables.
- Toast notifications and an accessible modal.
- Database support for MySQL, MariaDB, PostgreSQL and SQLite through `callismart/dbprism`.
- Release build tooling with asset minification.

### Changed

- PSR-4 file names and namespaces, Composer dependencies, and a dependency injection container.
- All admin pages use the shared request object and router.

### Removed

- The old API credentials page, replaced by service accounts.
- The Flysystem dependency.

### Fixed

- "Database is locked" errors on SQLite when several PHP processes write at once.

### Security

- Permission checks for asset uploads and edits in the hosted apps and themes REST handlers.
- System admin check on file downloads.

## [0.2.0] - 2025-12-08

### Added

- Several hosted app types: WordPress plugins, WordPress themes and software, sharing one hosted app base.
- Plugin metadata is read from the plugin's `readme.txt`; theme metadata from `style.css`.
- App tags, support URLs, preview and external repository URLs, screenshots and icons.
- Trash and restore for hosted apps, and bulk actions in the app list.
- Download tokens for every app type.
- License activation logging.
- The app type column in the app list.

### Changed

- License REST endpoints take the app type and slug. The `item_id` parameter is deprecated.
- Database access goes through a database abstraction layer.

### Fixed

- Automated cleanup of expired download tokens.

### Security

- Critical: a monetized app could be downloaded with any authorization token.

## [0.1.1] - 2025-11-13

### Added

- Database adapters for mysqli, PDO and WordPress.
- Request, response and URL classes, and a download API for every hosted app type.
- Licenses are handled by a new `License` class.

### Changed

- Error handling uses dedicated exception classes and consistent JSON responses.
- Asset uploads and deletions validate requests better.

## [0.1.0] - 2025-10-28

### Added

- Compose bulk messages in a rich text editor, with a REST endpoint to read them.

## [0.0.9] - 2025-10-23

### Added

- Bulk messages: send messages to the users of your apps from the admin.
- Sanitization helpers.

## [0.0.7] - 2025-09-11

### Added

- WordPress themes and software as hosted app types, with a ZIP uploader.
- An asset server for static files and images. Plugin icons are read from the package.
- Monetization provider settings.

### Changed

- Better readme detection inside uploaded ZIP files.

## [0.0.6] - 2025-09-03

### Added

- Monetization: pricing tiers and monetization providers, starting with WooCommerce.

## [0.0.5] - 2025-08-24

### Added

- Redesigned admin with dashboard, licenses, repository and options pages.
- REST API endpoints for licenses, plugins and the repository.

## [0.0.3] - 2025-01-30

### Added

- Markdown parser for plugin readmes, and encryption helpers.
- Uninstall cleanup.

## [0.0.1] - 2024-10-03

First release as a WordPress plugin. An internal 1.0.0 version number was used during early development in 2024.

### Added

- License management: add, edit and validate licenses remotely.
- Plugin repository with automatic updates for hosted plugins.
- Download tokens, with re-authentication.
- REST API authentication with OAuth and API credentials. REST is served over HTTPS only.
- Server statistics and charts.
