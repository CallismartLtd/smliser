# Dashboard

The admin dashboard is the system administrator's home base. It shows an overview of the platform and is the entry point to every administration area.

## Opening the dashboard

Sign in as a user with a platform role and open your admin URL prefix (default: `https://your-domain/smliser-admin`). The dashboard is for platform roles only; organizations never honour `admin.*` capabilities.

![Admin dashboard: the main dashboard view](../assets/screenshots/admin-01-dashboard.png)

## What the dashboard shows

The dashboard is a shell with:

- **Top menu** — links to the client dashboard, the home page, and logout.
- **Side menu** — the administration areas: Overview, Repository, Reviews, Licenses, Accounts, Broadcasts, Settings, Modules, and Tools. Each area lists only the pages the current role may open (AdminAreas). Anything not listed is the system administrator's alone.
- **Content area** — the current page.

Extension pages can add menu items and submenu tabs through `AdminDashboardRegistry`.

## Dashboard capabilities

| Page or action | Capability | Who |
|---|---|---|
| Overview | `admin.access` | Every platform role |
| Repository and its actions | `admin.repository` | Platform roles with `admin.access` and `admin.repository` |
| Licenses and purchases | `admin.licenses` | Platform roles with `admin.access` and `admin.licenses` |
| Accounts | `admin.accounts` | Platform roles with `admin.access` and `admin.accounts` |
| Broadcasts | `messaging.send_bulk` | Platform roles with the `messaging.send_bulk` capability |
| Settings, Modules, Tools, Updates, Maintenance | — | System administrator only (fail closed) |

Each individual action still needs its own capability (for example `hosted_apps.update`, `monetization.license.revoke`), and `admin.all_owners` to work on another owner's records.

## Admin areas reference

| Area | What it covers |
|---|---|
| Overview | Platform summary and quick links. |
| Repository | Hosted applications, releases, assets, artifacts, reviews, and monetization. |
| Reviews | App reviews and ratings: approve, reject, delete. |
| Licenses | All licenses, purchase review, license documents. |
| Accounts | Users, service accounts, owners, organizations, roles. |
| Broadcasts | Bulk messages to app users. |
| Settings | General, branding, email, cache, routes, monetization (system administrator). |
| Modules | Extensions and themes: install, enable, update, remove (system administrator). |
| Tools | Site health, diagnostics, background processing, updates, maintenance, signing key (system administrator). |

## Related guides

- [Users and permissions](users-and-permissions.md)
- [Repository](repository.md)
- [Settings overview](../settings/index.md)
- [Background processing](background-processing.md)
- [Updates](updates.md)
- [Maintenance](maintenance.md)
