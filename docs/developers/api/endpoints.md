# REST API endpoints

Version **v1** is mounted at `https://your-license-server/smliser/v1`.

Every route lists its HTTP method, path, authentication, arguments, and example. The full machine-readable description is also available at `GET /smliser/v1` (and `GET /smliser/v1?category=<name>` for one category).

## License endpoints

These activate, deactivate, validate, and uninstall licenses, and exchange credentials for download tokens. They use the license key and service ID (not a bearer token) and are subject to license-activation monitoring middleware.

### Activate a license

```
POST /smliser/v1/license-activation/{app_type}/{app_slug}
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `service_id` | string | yes | The service ID associated with the license key. |
| `license_key` | string | yes | The license key to activate. |
| `domain` | string | yes | The domain to associate the license activation with. |

### Deactivate a license

```
POST /smliser/v1/license-deactivation
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `license_key` | string | yes | The license key to deactivate. |
| `service_id` | string | yes | The service ID associated with the license. |
| `domain` | string | yes | The URL of the website where the license is currently activated. |

### Uninstall (free) a license

```
POST /smliser/v1/license-uninstallation
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `license_key` | string | yes | The license key to uninstall. |
| `service_id` | string | yes | The service ID associated with the license. |
| `domain` | string | yes | The URL of the website where the license is currently activated. |

On the public REST API, anyone with the license key and service ID may uninstall (free) a licensed site. No site-secret is required.

### Test a license's validity

```
POST /smliser/v1/license-validity-test/{app_type}/{app_slug}
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `license_key` | string | yes | The license key to validate. |
| `service_id` | string | yes | The service ID associated with the license. |
| `domain` | string | yes | The URL of the website where the license is currently activated. |

### Exchange for a download token

```
POST /smliser/v1/download-token/{app_type}/{app_slug}
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `license_key` | string | yes | The license key issued for the app. Send it in the request body, never in the URL. |
| `service_id` | string | yes | The service ID associated with the license. |
| `artifact` | string | no | File name of an artifact to download instead of the main package. |

The response includes a short-lived, signed download URL. Use it to fetch the package.

### Reauthenticate a download token

```
POST /smliser/v1/download-token-reauthentication/{app_type}/{app_slug}
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `domain` | string | yes | The domain where the plugin is installed. |
| `license_key` | string | yes | The license key to reauthenticate. |
| `download_token` | string | yes | The base64-encoded download token issued during license activation or the last reauthentication. |
| `service_id` | string | yes | The service ID associated with the license. |

## Repository endpoints

These query the public catalog of hosted applications and manage applications.

### Query the repository

```
GET /smliser/v1/repository
```

| Argument | Type | Required | Default | Meaning |
|---|---|---|---|---|
| `search` | string | no | | The search term. |
| `page` | integer | no | 1 | Current pagination number. |
| `limit` | integer | no | 25 | Maximum number of apps per page. |
| `app_slugs` | array | no | | An array of app slugs to filter by. |
| `app_types` | array | no | | An array of app types to filter by; every registered type when omitted. An unregistered type gets 400. |
| `fields` | array | no | | Optional fields of each app to return; unknown fields are ignored; every field when omitted. |
| `status` | string | no | `active` | The app status to list: active, deactivated, suspended, or trash. Statuses other than active are for system admins only (403 for anyone else). |

### Get a single application

```
GET /smliser/v1/repository/{app_type}/{app_slug}
```

Returns the application's details: name, type, slug, status, version, author, manifest, homepage, download URL, cover, screenshots, icons, tags, short description, sections, ratings, support URL, active installs, monetization, and timestamps.

### Create a new application

```
POST /smliser/v1/repository/{app_type}
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `app_name` | string | yes (POST) | The application name. |
| `app_author` | string | yes (POST) | The full name of the application author. |
| `app_author_url` | string | no | The author URL. |
| `app_version` | string | no | The application version. For WordPress plugins and themes, extracted from `readme.txt`/`style.css`; custom apps should define it in `app.json`. |
| `app_download_url` | string | no | Alternative download URL; leave empty to serve from this server. |
| `app_support_url` | string | no | Support URL. |
| `app_homepage_url` | string | no | Homepage URL. |
| `app_preview_url` | string | no | Preview URL for WordPress themes. |
| `app_documentation_url` | string | no | Documentation URL. |
| `app_external_repository_url` | string | no | External repository URL for WordPress themes. |
| `app_zip_file` | binary | no | The app zip file (multipart/form-data). Required for new applications. |
| `force` | string | no | Set to `"true"` to upload a package whose version is older than the current version. |
| `app_json_file` | binary | no | An `app.json` file (multipart/form-data), served in the `manifest` property. |

### Update an existing application

```
PUT /smliser/v1/repository/{app_type}/{app_slug}
PATCH /smliser/v1/repository/{app_type}/{app_slug}
```

Same arguments as create; `app_name` and `app_author` are not required.

### Delete an existing application

```
DELETE /smliser/v1/repository/{app_type}/{app_slug}
```

### Get an application's release

```
GET /smliser/v1/repository/{app_type}/{app_slug}/release
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `artifact` | string | no | Name of a ZIP artifact to download instead of the main package. Its integrity is the developer's `<name>.sha256` and `<name>.sha256.sig` artifacts; version and security are then null. |

### List an application's reviews

```
GET /smliser/v1/repository/{app_type}/{app_slug}/reviews
```

| Argument | Type | Required | Default | Meaning |
|---|---|---|---|---|
| `page` | integer | no | 1 | Current pagination number. |
| `limit` | integer | no | 10 | Maximum number of reviews per page, up to 100. |

### App assets

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/smliser/v1/repository/{app_type}/{app_slug}/assets/{asset_type}` | Bulk upload assets of a type (icon, cover, banner, screenshots). |
| `PUT` | `/smliser/v1/repository/{app_type}/{app_slug}/assets/{asset_type}/{asset_name}` | Create or replace a single asset file. |
| `DELETE` | `/smliser/v1/repository/{app_type}/{app_slug}/assets/{asset_name}` | Delete an asset file. |

### App artifacts

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/smliser/v1/repository/{app_type}/{app_slug}/artifacts` | Upload an artifact (multipart `artifact_file`). |
| `PUT` | `/smliser/v1/repository/{app_type}/{app_slug}/artifacts/{artifact_filename}` | Create or replace an artifact. |
| `DELETE` | `/smliser/v1/repository/{app_type}/{app_slug}/artifacts/{artifact_filename}` | Delete an artifact. |

Artifact arguments: `artifact_file` (binary, required to upload), `canonical_filename` (string, name to store under).

## Licensing API (remote stores)

These endpoints are for stores outside this server (WooCommerce, a custom shop) that sell tiers and issue licenses. They authenticate with a service account (`Authorization: Bearer <api key>`). A store can only see and change the licenses it issued.

### List your pricing tiers

```
GET /smliser/v1/licensing/tiers
```

Returns the tiers this store can issue from: those with an offer for its service account.

### Issue a license

```
POST /smliser/v1/licensing/licenses
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `tier_id` | integer | yes | The ID of the pricing tier sold (from `GET licensing/tiers`). |
| `external_ref` | string | yes | Your reference for the sale (order or subscription ID). Issuing again with the same reference returns the license already issued. |
| `licensee_email` | string | yes | The buyer's email address; the license is delivered to it. |
| `licensee_name` | string | no | The buyer's name. |
| `service_id` | string | no | The ID the buyer's sites activate with, together with the license key. Generated when empty. |
| `starts_at` | string | no | When the license starts (a date, read as UTC without a time zone). Now when empty. |

Issuing again with the same `external_ref` returns the same license (idempotent).

### Find a license by sale reference

```
GET /smliser/v1/licensing/licenses?external_ref=<ref>
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `external_ref` | string | yes | Your reference for the sale the license was issued for. |

### Get a license

```
GET /smliser/v1/licensing/licenses/{license_id}
```

Read one license the calling store issued.

### Change a license

```
PATCH /smliser/v1/licensing/licenses/{license_id}
```

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `max_allowed_domains` | integer | no | The number of domains the license can be activated on; `-1` for unlimited. |
| `features` | array | no | The features the license includes; a list or comma-separated string. |
| `end_date` | string | no | When the license ends (a date); empty or null for no end. |
| `status` | string | no | The license status; empty to calculate it from its dates. `"revoked"` needs the `monetization.license.revoke` capability. |

### Monetization provider webhook

```
POST /smliser/v1/monetization/webhooks/{provider}
```

Where a monetization provider's payment platform posts its webhooks. The server verifies the request came from the platform, then turns it into payment events (paid, check, failed, renewed, refunded, cancelled).

## Broadcasts

### Bulk messages

```
GET /smliser/v1/broadcasts
```

| Argument | Type | Required | Default | Meaning |
|---|---|---|---|---|
| `page` | integer | no | 1 | Page number for pagination. |
| `limit` | integer | no | 10 | Number of messages per page. |
| `app_slugs` | array | no | | An array of app slugs to filter by. |
| `app_types` | array | no | | An array of app types to filter by (e.g. `plugin`, `theme`). |

## Testing

### Mock inbox (testing)

```
GET /smliser/v1/mock-inbox
```

Mock inbox route for testing. Not for production use.

## Index and OPTIONS

```
GET /smliser                       Every version, with its categories.
GET /smliser/v1                    Version 1's routes, grouped by category.
OPTIONS /smliser/v1/<route>        A route's description and Allow header.
```

## Related guides

- [REST API](../../index.md)
- [Authentication](authentication.md)
- [Licensing API](licensing.md)
- [Releases and downloads](releases-and-downloads.md)
- [Responses and errors](responses-and-errors.md)
- [Examples](examples.md)
