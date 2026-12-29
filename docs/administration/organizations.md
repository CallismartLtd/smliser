# Organizations

Organizations group users into multi-tenant teams with their own members, roles, invitations, and an organization avatar. An organization can own applications, and its members manage those applications according to their organization role.

## What an organization is

An organization is a shared workspace. It can:

- Own one or more hosted applications.
- Have members with organization roles (`organization_admin`, `resource_admin`, `app_manager`, `license_manager`, `analyst`, `viewer`).
- Send and accept invitations.
- Have an organization avatar.
- Be the context a user "acts for" when managing organization-owned apps.

## Organization roles

| Role | Can |
|---|---|
| **organization_admin** | Full control of the organization: members, roles, invitations, apps, licenses, monetization. |
| **resource_admin** | Manage the organization's apps and their releases, assets, and licenses. |
| **app_manager** | Manage an application: details, releases, assets, artifacts. |
| **license_manager** | Issue, edit, suspend, revoke, and delete licenses for the organization's apps; free sites. |
| **analyst** | Read-only access to the organization's apps, licenses, and analytics. |
| **viewer** | Read-only access: view and download repository items. |

Organization `viewer` and `analyst` roles get read-only access to their organization's apps.

## Managing an organization

From **Admin → Accounts → Access control** (administrators) or **Client dashboard → Organizations** (members):

- Create an organization.
- Invite members by email.
- Accept or decline invitations.
- Change a member's role.
- Remove a member.
- Leave an organization.
- Rename an organization.
- Update or remove the organization avatar.
- Delete an organization.

A user can belong to multiple organizations and switches between them with a context switcher. When a user acts for an organization, the client dashboard shows that organization's apps, licenses, and sales.

## Applications and organizations

An application has a single owner: a user or an organization. Organization-owned applications are managed by members whose organization role allows it. To work on another owner's records, use `Principal::acts_for_every_owner()`, never `is('system_admin')` directly.

An application owner can transfer the application to another user or organization through a transfer offer (client dashboard → Apps → an app → transfer), which the recipient accepts. A suspended app or an app in the trash cannot be transferred; transfers expire after a set number of days.

## Related guides

- [Users and permissions](users-and-permissions.md)
- [Application owners — registering applications](../application-owners/registering-applications.md)
- [Application owners — licenses](../application-owners/licenses.md)
