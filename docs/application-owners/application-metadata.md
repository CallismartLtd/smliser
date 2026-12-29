# Application metadata

Each application has metadata that appears on its repository page and in its client-dashboard page. Edit it from the application's page (**Apps → your app**).

## Core fields

| Field | Required | Meaning |
|---|---|---|
| **Name** | Yes | The public name of the application. |
| **Author** | Yes | The full name of the application author. |
| **Author profile URL** | No | Link to the author's profile or website. |
| **Homepage URL** | No | The application's homepage. |
| **Support URL** | No | Where customers get support. |
| **Documentation URL** | No | The application's documentation. |
| **Download URL** | No | An alternative URL to serve downloads from. Leave empty to serve downloads from this site. |

## Manifest (`app.json`)

Custom applications can include an `app.json` manifest in the package. It provides:

- `version` — the application version.
- `short_description` — a short description.
- `tags` — tags for the repository.
- `manifest` — additional data served in the `manifest` property of the REST API response.

The version is read from the manifest (or from `readme.txt`/`style.css` for WordPress plugins and themes).

## Type-specific fields

| Type | Additional fields |
|---|---|
| **WordPress Theme** | Preview URL, External repository URL. |
| **WordPress Plugin** | (none beyond the core fields) |
| **Software** | Documentation URL (generic types). |

## Status

Set the application's status: active, deactivated, suspended, or trash. A suspended app is the platform's decision; its owner cannot change its status.

## Assets

Assets describe the application visually:

- **Icon** — one image, shown on the application card and page.
- **Cover** — one image, shown at the top of the application's page.
- **Banner** — one image (WordPress plugin/theme conventions).
- **Screenshots** — numbered images showing the application in use.

Each asset type has naming rules; name each file according to the convention shown on the upload screen. Upload assets from the application's page → **Assets**.

## Verifying the metadata

Open the application's public repository page and confirm the name, author, version, description, and screenshots appear correctly.

## Related guides

- [Registering applications](registering-applications.md)
- [Packages and assets](packages-and-assets.md)
- [Releases](releases.md)
