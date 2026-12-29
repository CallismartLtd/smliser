# REST API

Smart License Server exposes a versioned REST API for licenses, hosted applications, releases, downloads, monetization webhooks, and bulk messages. The current version is **v1**.

## API root

```
https://your-license-server/smliser/v1
```

Every response is JSON. The API requires HTTPS (plain HTTP is rejected, except for a local development copy whose configured address is plain HTTP on localhost).

## Discovering the API

- `GET /smliser` — every API version, with its categories.
- `GET /smliser/v1` — version 1's routes, grouped by category. Add `?category=<name>` to narrow to one category.
- `OPTIONS` on any route or the index — the route's description and an `Allow` header. Guards do not run for OPTIONS; it only describes.

## Authentication

REST requests are authenticated in one of three ways (first match wins):

1. **Browser session** — a valid CSRF header (`X-CSRF-Token`) and a signed-in session cookie. A cookie alone is never enough, so another site cannot make a signed-in browser call the API.
2. **Service account** — an `Authorization: Bearer <api key>` header. Used by remote stores and scripts.
3. **Guest** — no principal; each route's guard decides what guests may do.

See [Authentication](authentication.md).

## Route categories

| Category | What it covers |
|---|---|
| `license` | License activation, deactivation, uninstallation, validity test, download token exchange. |
| `repository` | Query the repository, get one application, get a release, list reviews, create/update/delete applications, manage assets and artifacts. |
| `licensing` | The Licensing API for remote stores: list tiers, issue a license, find a license by sale reference, read and change a license. |
| `broadcasts` | Bulk messages. |
| `testing` | Mock inbox (testing only). |

## Endpoints

See [Endpoints](endpoints.md) for the full route reference, and [Licensing](licensing.md) and [Releases and downloads](releases-and-downloads.md) for workflow-oriented guides.

## Responses and errors

Every response is JSON. Successful responses carry the resource data. Errors return `{ success: false, message, field_id }` (endpoints) or `{ error, message, data }` (REST), with an HTTP status code: 400 bad input, 401 authentication needed, 403 not allowed, 404 not found, 405 method not allowed, 409 conflict, 410 not for sale, 503 provider unavailable.

See [Responses and errors](responses-and-errors.md).

## Examples

Working cURL and PHP examples for the most common flows are in [Examples](examples.md).

## Rate limits

The site-wide **API Rate Limit (per minute)** setting (default `60`) applies to API clients. See [Settings → General](../../settings/general.md).

## Related guides

- [PHP integration](../php-integration.md)
- [Licensing API for remote stores](licensing.md)
- [Application owners — publishing](../../application-owners/publishing.md)
- [Reference — environment variables](../../reference/environment-variables.md)
