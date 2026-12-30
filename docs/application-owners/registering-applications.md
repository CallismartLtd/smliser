# Registering applications

An **application** is a piece of software you publish: a custom application, a WordPress plugin, a WordPress theme, or any registered app type. Each application has a type, a name, a slug, a version, and downloadable packages and artifacts.

## Before you start

Prepare a demonstration package — a `.zip` file containing your software. WordPress plugins and themes extract their version from `readme.txt` and `style.css`; custom applications should define the version in `app.json`.

## Registering an application

### In the client dashboard

1. Open the **Client dashboard**.
2. Go to **Apps** and click **Upload an app**.
3. Choose an application type:
   - **Software** — any other software package (`.zip`).
   - **WordPress Plugin** — a plugin for WordPress sites.
   - **WordPress Theme** — a theme for WordPress sites.
   - Custom app types added through extensions may also appear here.
4. Upload the application package (`.zip`). For a new application the package is required.
5. Fill in the details:
   - **Name** (required) — the public name of the application.
   - **Author** (required) — the full name of the application author.
   - **Author profile URL**, **Homepage URL**, **Support URL**, **Documentation URL** (optional).
6. Click **Save**.

The application is created with status **active**. Its version is read from the package. You receive a **slug** (a URL-friendly identifier derived from the name) and a **public URL** on your repository, for example `https://your-domain/repository/software/my-demo-app`.

![Client dashboard: the list of the owner's applications](../assets/screenshots/client-02-apps.png)

### From the admin dashboard

Administrators can also register applications from **Admin → Repository**. The admin flow covers the same fields plus storage, monetization, and reviews.

## What you can do after registering

| Task | Where |
|---|---|
| Edit details (name, author, URLs) | Apps → your app → details |
| Change status (active, deactivated, suspended) | Apps → your app → details |
| Upload a new version | Apps → your app → artifacts |
| Upload assets (icon, cover, banner, screenshots) | Apps → your app → assets |
| Upload artifacts (checksums, release notes) | Apps → your app → artifacts |
| Set monetization (pricing tiers) | Apps → your app → monetization |
| View downloads and statistics | Apps → your app → stats |
| Transfer the app to another owner | Apps → your app → transfer |

## Application statuses

| Status | Meaning |
|---|---|
| **active** | Offered in the repository and available for download. |
| **deactivated** | Not offered; existing licenses keep working. |
| **suspended** | The platform's decision: the owner sees why and cannot change its status. |
| **trash** | Deleted but recoverable until purged. |

## Uploading a new version

When you upload a package whose `app_version` is older than the current version, the upload is refused unless you set `force` to `true`. This prevents accidentally replacing a newer version with an older one.

## Related guides

- [Application metadata](application-metadata.md)
- [Releases](releases.md)
- [Packages and assets](packages-and-assets.md)
