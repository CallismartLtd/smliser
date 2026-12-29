# Administration

Operate the platform: manage users and permissions, organizations, the application repository, email, cache, background processing, updates, and maintenance.

The admin dashboard is for **platform roles** only. Every admin page and admin JSON action belongs to an area; anything not listed is the system administrator's alone (fail closed). To work on another owner's records, use `Principal::acts_for_every_owner()`, never `is('system_admin')` directly.

```text
Dashboard             Overview of the platform
Users and permissions Accounts, roles, capabilities, service accounts
Organizations         Multi-tenant organizations, members, invitations
Repository            Hosted applications, releases, assets, reviews
Email                 Providers, templates, delivery
Cache                 Adapters, statistics, flushing
Background processing Schedules, queue, worker
Updates               Check, install, rollback, automatic updates
Maintenance           Mode, diagnostics, health, signing key
```

## Admin dashboard areas and who may use them

| Area | Capability | Who |
|---|---|---|
| Overview | `admin.access` | Every platform role |
| Repository | `admin.repository` | Apps, their monetization, files, and reviews |
| Licenses | `admin.licenses` | Licenses, purchase requests, license documents |
| Accounts | `admin.accounts` | Users, service accounts, owners, organizations, roles |
| Broadcasts | `messaging.send_bulk` | Bulk messages to app users |

Anything not listed — settings, modules, tools, background jobs, maintenance, updates, renaming an app's slug — is the **system administrator's alone**. The map fails closed.

Each action still needs its own capability where it is carried out (for example `hosted_apps.update`, `monetization.license.revoke`), and `admin.all_owners` to work on another owner's records.

## Navigating the admin dashboard

The admin dashboard is not themed. Its shell contains:

- A top menu with links to the client dashboard, the home page, and logout.
- A side menu with the areas above, each with submenu tabs.
- The current page's content area.

Extension pages can add menu items and submenu tabs through `AdminDashboardRegistry`.

## Administration tasks

| Task | Where |
|---|---|
| Create and manage users | Admin → Accounts → Access control |
| Manage roles and capabilities | Admin → Accounts → Access control |
| Create service accounts | Admin → Accounts → Access control |
| Create and manage organizations | Admin → Accounts → Access control |
| Register and manage applications | Admin → Repository |
| Manage pricing tiers and monetization | Admin → Repository → an app → Monetization |
| Review and confirm purchases | Admin → Licenses → Purchases |
| Issue and manage licenses | Admin → Licenses |
| Configure email | Settings → Email |
| Configure cache | Settings → Cache |
| Configure URL prefixes | Settings → Routes |
| Run background jobs | Tools → Background Processing |
| Check for and apply updates | Tools → Updates |
| Put the site in maintenance mode | Tools → Maintenance |
| View diagnostics and health | Tools → Site Health / System Diagnostics |
| Manage the package signing key | Tools → Signing Key |

## Related guides

- [Users and permissions](users-and-permissions.md)
- [Organizations](organizations.md)
- [Repository](repository.md)
- [Email](email.md)
- [Cache](cache.md)
- [Background processing](background-processing.md)
- [Updates](updates.md)
- [Maintenance](maintenance.md)
- [Dashboard](dashboard.md)
