# REST API — Releases and downloads

Query the repository for applications and releases, and download licensed packages.

## Query the repository

```
GET /smliser/v1/repository
```

Filter and paginate the public catalog of hosted applications:

| Argument | Type | Required | Default | Meaning |
|---|---|---|---|---|
| `search` | string | no | | The search term. |
| `page` | integer | no | 1 | Current pagination number. |
| `limit` | integer | no | 25 | Maximum number of apps per page. |
| `app_slugs` | array | no | | Filter by app slugs. |
| `app_types` | array | no | | Filter by app types (`software`, `wpplugin`, `wptheme`, or registered custom types). |
| `fields` | array | no | | Fields of each app to return. |
| `status` | string | no | `active` | `active`, `deactivated`, `suspended`, or `trash`. Non-active statuses are for system admins only. |

Example:

```bash
curl "https://your-license-server/smliser/v1/repository?type=wpplugin&limit=10"
```

## Get one application

```
GET /smliser/v1/repository/{app_type}/{app_slug}
```

Returns the application's full details: name, type, slug, status, version, author, manifest, homepage, download URL, cover, screenshots, icons, tags, short description, sections, ratings, monetization, and timestamps.

## Get an application's release

```
GET /smliser/v1/repository/{app_type}/{app_slug}/release?artifact=acme-1.2.0.zip
```

Returns what an update client downloads for the application: the main package, or an artifact when `artifact` is given. The response includes version and security information (null when an artifact is requested).

## Download a licensed package

A license holder downloads a package through the download token exchange:

```
POST /smliser/v1/download-token/{app_type}/{app_slug}
```

Body: `license_key`, `service_id`, optional `artifact`.

The response includes a short-lived, signed download URL. Fetch it to get the package.

If the download token expires, reauthenticate:

```
POST /smliser/v1/download-token-reauthentication/{app_type}/{app_slug}
```

Body: `domain`, `license_key`, `download_token`, `service_id`.

## cURL example: download a package

```bash
# 1. Get a short-lived download token
TOKEN_RESPONSE=$(curl -s -X POST https://your-license-server/smliser/v1/download-token/software/my-app \
  -H "Content-Type: application/json" \
  -d '{"license_key":"SMLISER-ABCD-EFGH","service_id":"site-123"}')

# 2. Extract the signed download URL from the response and fetch it
DOWNLOAD_URL=$(echo "$TOKEN_RESPONSE" | php -r 'echo json_decode(STDIN)->download_url ?? "";')
curl -LO "$DOWNLOAD_URL"
```

## Related guides

- [REST API — endpoints](endpoints.md)
- [REST API — licensing](licensing.md)
- [PHP integration](../php-integration.md)
- [License holders — downloads](../../license-holders/downloads.md)
