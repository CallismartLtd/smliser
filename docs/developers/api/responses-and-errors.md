# REST API — Responses and errors

Every REST API response is JSON. The API returns standard HTTP status codes and a consistent error body.

## Successful responses

Successful responses carry the resource data, with an `application/json; charset=utf-8` content type:

```json
{
  "success": true,
  "data": { ... }
}
```

Some endpoints return `null` with a 204 status when there is no content.

## Error responses

Client errors return:

```json
{
  "error": "not_found",
  "message": "The requested resource could not be found.",
  "data": { "message": "The requested resource could not be found." }
}
```

Endpoints that validate input return:

```json
{
  "success": false,
  "message": "...",
  "field_id": "..."
}
```

## HTTP status codes

| Code | Meaning |
|---|---|
| `200` | OK — the request succeeded. |
| `204` | No content. |
| `400` | Bad input — missing or invalid arguments. |
| `401` | Authentication needed — presented credentials failed (invalid bearer token). |
| `403` | Not allowed — the principal is not permitted, or HTTPS is required. |
| `404` | Not found — the resource does not exist, or the caller is not allowed to see it (foreign records answer 404). |
| `405` | Method not allowed — the path exists but not with this HTTP method. |
| `409` | Conflict — for example, issuing a license that conflicts with an existing one, or a package version older than current without `force`. |
| `410` | Not for sale — the tier cannot be bought (no price, no ready provider, selling off, archived). |
| `413` | Payload too large — the upload exceeds `post_max_size` or `upload_max_filesize`. |
| `503` | Provider unavailable — retry may succeed (for example, a payment provider lookup failed). |

## Validation errors

When a request's arguments fail validation, the server answers `400` and names the offending `field_id`, so a form can point at the invalid field.

A price that cannot be read during a migration is left out, and the tier is not for sale until its owner adds a price.

## HTTPS

The API requires HTTPS. Plain-HTTP requests are rejected with `403` unless the installation's configured address is plain HTTP on localhost (a local development copy).

## Rate limits

The site-wide **API Rate Limit (per minute)** setting (default `60`) applies to API clients. See [Settings → General](../../settings/general.md).

## cURL error example

```bash
curl -s -i -X POST https://your-license-server/smliser/v1/licensing/licenses \
  -H "Authorization: Bearer <key>" \
  -H "Content-Type: application/json" \
  -d '{"tier_id": 99999}'
```

```
HTTP/1.1 404 Not Found
Content-Type: application/json; charset=utf-8

{"error":"tier_not_found","message":"The pricing tier does not exist.","data":{"status":404}}
```

## Related guides

- [REST API](../../index.md)
- [REST API — endpoints](endpoints.md)
- [REST API — licensing](licensing.md)
