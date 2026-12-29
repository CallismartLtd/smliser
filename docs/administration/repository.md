# Repository

The repository is the public catalog of hosted applications. Visitors browse applications by type, view an application's details, pricing, screenshots, and downloads, and read reviews. Application owners manage their applications here: upload packages, add assets and artifacts, set monetization, and moderate reviews.

## Application types

Smart License Server ships with three application types:

| Type | For |
|---|---|
| **Software** | Any other software package (`.zip`). |
| **WordPress Plugin** | Plugins for WordPress sites. |
| **WordPress Theme** | Themes for WordPress sites. |

Extensions can register additional application types through `HostedAppsRegistry`.

## Managing applications

From **Admin → Repository** (administrators) or **Client dashboard → Apps** (application owners):

- Upload an application package (a `.zip` file). For a new application the package is required.
- Edit the application's details: name, author, author profile URL, homepage URL, support URL, documentation URL, download URL.
- Change the application's status: active, deactivated, suspended, or trash.
- View the application's health report.
- Browse the application's storage (admin only).
- Rename the application's slug (administrator only).
- Delete the application.

### Application statuses

| Status | Meaning |
|---|---|
| **active** | Offered in the repository and available for download. |
| **deactivated** | Not offered; existing licenses keep working. |
| **suspended** | The platform's decision: the owner sees why it is not offered and cannot change its status. |
| **trash** | Deleted but recoverable until purged. |

A suspended app is the platform's decision: its owner sees why it is not offered and cannot change its status (HostingController enforces it).

## Application details

Each application page shows:

- Name, type, slug, version, author, status.
- The manifest (`app.json`) if present.
- The package size and download URL.
- Monetization status (monetized or free) and pricing tiers.
- Assets: icon, cover, banner, screenshots.
- Artifacts: the main package and optional additional files.
- Reviews and ratings.
- Statistics: downloads and client access figures (last 30 days).

## Assets and artifacts

**Assets** are images that describe the application: icon, cover, banner, and screenshots. They are shown on the application's page in the repository and on its client-dashboard page. Each asset type has naming rules:

| Asset | Naming rule |
|---|---|
| Icon | One image; named from the allowed icon names. |
| Banner | One image; named from the allowed banner names. |
| Cover | One image; delete the current one to upload another. |
| Screenshot | Numbered in the order added; name a file `screenshot-2` to give it that place. |

**Artifacts** are downloadable files: the main package (`.zip`) and optional additional files such as checksums, signatures, or release notes.

Upload assets and artifacts from the application's page (**Assets** and **Artifacts** sections). The maximum upload size is shown on the page.

## Monetization

To sell an application, add at least one **pricing tier** from the application's page → **Monetization**. See [Settings › Monetization](../settings/monetization.md) and [Application owners → Publishing](../application-owners/publishing.md).

## Reviews

Visitors can rate and review applications. Settings control:

- **Allow guest reviews** — whether visitors without an account can rate and review apps. Guests give their name and email address; only a keyed hash of the address is stored, and each address can review an app once.
- **Moderate reviews** — hold new and changed reviews until an administrator approves them. Only approved reviews are shown publicly and counted in an application's rating.

From **Admin → Reviews**, administrators approve, reject, or delete reviews. Application owners can reply to reviews of their own apps.

## Related guides

- [Application owners — registering applications](../application-owners/registering-applications.md)
- [Application owners — releases](../application-owners/releases.md)
- [Application owners — packages and assets](../application-owners/packages-and-assets.md)
- [Settings — monetization](../settings/monetization.md)
