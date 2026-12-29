# Users and permissions

Smart License Server controls what people can do with **roles** and **capabilities**. A role is a named collection of capabilities; a capability is a single permission such as `hosted_apps.update` or `monetization.license.issue`.

## Platform roles vs organization roles

| Kind | Where held | What they open | Examples |
|---|---|---|---|
| **Platform roles** | Outside any organization | The admin dashboard (`admin.*` capabilities) | `system_admin`, `security_admin`, `repository_admin`, `support_agent` |
| **Organization roles** | Inside one organization | That organization's apps and resources | `organization_admin`, `resource_admin`, `app_manager`, `license_manager`, `analyst`, `viewer` |

Platform roles hold `admin.*` capabilities, which organizations never honour. A user can hold a platform role and also be a member of organizations.

## Platform roles

Platform roles are held outside organizations and open the admin dashboard.

| Role | What it can do |
|---|---|
| **system_admin** | Everything: all admin areas, settings, modules, tools, updates, maintenance. Can work on any owner's records with `admin.all_owners`. |
| **security_admin** | Security-related administration: accounts, access control, service accounts. |
| **repository_admin** | The application repository: apps, releases, assets, monetization, reviews. |
| **support_agent** | Support-focused administration: licenses, purchases, license documents. |

## Organization roles

Organization roles are held inside one organization and govern that organization's apps and resources.

| Role | Can |
|---|---|
| **organization_admin** | Full control of the organization: members, roles, invitations, apps, licenses, monetization. |
| **resource_admin** | Manage the organization's apps and their releases, assets, and licenses. |
| **app_manager** | Manage an application: details, releases, assets, artifacts. |
| **license_manager** | Issue, edit, suspend, revoke, and delete licenses for the organization's apps; free sites. |
| **analyst** | Read-only access to the organization's apps, licenses, and analytics. |
| **viewer** | Read-only access: view and download repository items. |

## Capabilities

Capabilities are the actual permissions checked in code. Examples:

| Capability | What it allows |
|---|---|
| `admin.access` | Enter the admin dashboard. |
| `admin.repository` | Use the repository area. |
| `admin.licenses` | Use the licenses area. |
| `admin.accounts` | Use the accounts area. |
| `messaging.send_bulk` | Send bulk messages. |
| `hosted_apps.update` | Update a hosted application. |
| `hosted_apps.delete` | Delete a hosted application. |
| `monetization.create` | Create pricing tiers. |
| `monetization.update` | Update pricing tiers. |
| `monetization.license.issue` | Issue a license by hand. |
| `monetization.license.update` | Edit, suspend, or reactivate a license. |
| `monetization.license.uninstall_domain` | Free an activated site. |
| `monetization.license.revoke` | Revoke a license for good. |
| `monetization.license.delete` | Delete a license. |

The full capability matrix is in `src/Security/Permission/DefaultRoles.php`. Built-in roles take their capabilities from that file on every request; they are never stored, so changing a built-in role there reaches every installation with the update and needs no migration. Only custom roles store their capabilities (the `role_caps` table).

## Managing users and accounts

From **Admin → Accounts → Access control**:

- Create and edit users.
- Assign users to organizations and roles.
- Create service accounts (for remote stores and API clients).
- Give a service account a key and allow it to work on specific applications.
- Delete accounts.

A user's email must be verified before licenses are linked to their account. Unverified accounts can still sign in, but a license issued to their email is linked once the address is verified.

## Service accounts

A service account acts for a person or an organization. It is not a provider by itself. Remote stores authenticate with a service account key and call the REST Licensing API. The service account must be allowed to work on the application (`ServiceAccount::may_work_on_app()`).

Create service accounts from **Admin → Accounts → Access control**. Each service account has a key: give it to the store and store it securely. A store can only see and change the licenses it issued.

## Owners

Every hosted application has an owner: a user or an organization. The owner manages the application's releases, metadata, assets, and licenses. An application owner can transfer the application to another user or organization through a transfer offer the recipient accepts (**Client dashboard → Transfers**).

## Checking permissions

- A page is shown only if the current principal's role allows it (AdminAreas for the admin dashboard; visibility callbacks for the client dashboard).
- Each action still needs its own capability where it is carried out.
- Unknown or foreign records answer **404**; missing capability answers **403**.

## Related guides

- [Organizations](organizations.md)
- [Repository](repository.md)
- [Application owners — licensing](../application-owners/licenses.md)
- [Reference — Glossary](../reference/glossary.md)
