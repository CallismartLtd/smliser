# Introduction

Smart License Server is a **self-hosted PHP application** for developers, organizations, and freelancers who need to privately host any kind of software — custom applications, WordPress plugins, WordPress themes, and more — with full control over updates, distribution, and licensing.

WordPress plugins and themes are just two of the supported **application types** (alongside generic "software"). The platform is highly extensible: developers can register additional custom app types through extensions by implementing the relevant contracts, so you are not limited to WordPress.

It ships with a UI and tooling to monitor app usage and licensing, monetize your software through any payment platform, and integrate with up to **eight email service providers** and **five cache adapters** out of the box.

## What problems it solves

If you distribute software — a custom application, a WordPress plugin, a theme, or any other PHP or non-PHP package — you need a way to:

- Host the package files privately so only paying customers can download them.
- Issue license keys that customers activate on their sites.
- Limit how many sites a license can be active on and when it expires.
- Serve updates only to licenses that are current.
- Track who bought what, and when their license renews or expires.

Smart License Server does all of this in one application, with a web interface for administrators and application owners, and a client dashboard for your customers.

## Key concepts and terminology

| Term | Meaning |
|---|---|
| **Application** (hosted app) | A piece of software you publish: a custom application, a WordPress plugin, a WordPress theme, or any registered app type. Each has a type (`software`, `wpplugin`, `wptheme`, or a custom type), a name, a slug, a version, and downloadable packages and artifacts. |
| **Release** | A published version of an application, with a main package file (`.zip`) and optional artifacts (checksums, signatures, release notes). |
| **Pricing tier** | One thing an application sells: the license template (term, sites, features, start date) and its pricing (free or paid, in one or more currencies). |
| **License** | What a buyer receives: a license key, a service ID, a set of allowed activations (sites), an expiry, and the tier's features. |
| **License key** | The secret a customer's site sends to activate the license. |
| **Service ID** | The identifier a customer's site activates the license with, together with the license key. Generated when not provided. |
| **Activation** | A record that a license is active on a particular site (domain). |
| **Application owner** | A user or organization that owns one or more hosted applications and manages their releases, metadata, and licenses. |
| **License holder** | A customer who has been issued a license and manages activations and downloads in the client dashboard. |
| **Provider** | Who takes payment and proves a sale happened. Built-in: **Manual payment** (on-site) and **Remote store** (remote). Extensions can add more on-site providers. |
| **System administrator** | The person who installs and operates the server: configures settings, email, cache, background jobs, users, and roles. |
| **Client dashboard** | The customer-facing portal: sign-up, sign-in, licenses, purchases, apps (for owners), account, and security settings. |
| **Repository** | The public catalog of hosted applications visitors can browse and download from. |

## What comes out of the box

- Database-agnostic: MySQL, MariaDB, PostgreSQL, or SQLite with no code changes.
- Standalone and pluggable: runs as a standalone web app and CLI tool; other hosts plug in through the `Environment` abstraction.
- Role-based access control with fine-grained capabilities.
- Multi-tenant organizations with members, roles, invitations, and organization avatars.
- Background job processing: a queue, worker, and scheduler handle emails, notifications, expiry reminders, and cleanup.
- Versioned REST API for licenses, hosted apps, releases, downloads, and bulk messages.
- Eight email providers (PHP mail, SMTP, Brevo, SendGrid, Mailgun, Postmark, Resend, Amazon SES) and five cache adapters (runtime, binary file, APCu, Memcached, Redis, SQLite).
- Gettext-based translations in eight languages plus right-to-left support.

## How this section is organised

1. **[Requirements](requirements.md)** — PHP version, extensions, database, web server.
2. **[Installation](installation.md)** — Single-file installer or archive; browser or command line.
3. **[First-time setup](first-time-setup.md)** — Database, administrator account, site URL, setup token.
4. **[First application & license](first-application-and-license.md)** — Register an app, publish a release, create and activate a license.
5. **[Verification](verification.md)** — Confirm the system works end to end.
