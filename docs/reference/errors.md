# Reference — Errors

Common error codes and what they mean.

## HTTP status codes

| Code | Meaning |
|---|---|
| `200` | OK — the request succeeded. |
| `204` | No content. |
| `400` | Bad input — missing or invalid arguments. |
| `401` | Authentication needed — presented credentials failed (invalid bearer token). |
| `403` | Not allowed — the principal is not permitted, or HTTPS is required. |
| `404` | Not found — the resource does not exist, or is not visible to the caller (foreign records answer 404). |
| `405` | Method not allowed — the path exists but not with this HTTP method. |
| `409` | Conflict — for example, an older package version without `force`, or a license that cannot be changed. |
| `410` | Not for sale — the tier cannot be bought (no price, no ready provider, selling off, archived). |
| `413` | Payload too large — the upload exceeds `post_max_size` or `upload_max_filesize`. |
| `503` | Provider unavailable — retry may succeed (for example, a payment provider lookup failed). |

## REST API error codes

| Code | Meaning |
|---|---|
| `rest_https_required` | The REST API requires a secure (HTTPS) connection. |
| `rest_authentication_failed` | The API key could not be verified. |
| `rest_unknown_category` | There is no category by that name in the API version. |
| `tier_not_found` | The pricing tier does not exist. |
| `tier_archived` | The pricing tier is archived and issues no new licenses. |
| `invalid_source` | A provider reference needs a provider ID. |
| `invalid_email` | The licensee email is invalid. |
| `missing_email` | The licensee email is required. |
| `app_not_found` | The app this tier belongs to does not exist. |

## Application errors

| Code | Meaning |
|---|---|
| `hosted_app_error` | A hosted app operation failed (for example, the registry was called without a container). |
| `invalid_input` | The request body could not be read or was malformed. |
| `payload_too_large` | The upload is too large for the server's limits. |
| `internal_server_error` | An unexpected server error. Check `storage/logs/error.log`. |
| `method_not_allowed` | The request method is not allowed on this server. |
| `not_found` | The requested resource could not be found. |

## Where to look

- `storage/logs/error.log` — PHP errors and exceptions.
- **Tools → Site Health** — server and extension checks.
- **Tools → System Diagnostics** — deeper configuration checks.
- **Tools → Background Processing** — job queue and schedule status.
- **Settings → Cache → Cache statistics** — cache hit/miss ratio.

## Related guides

- [REST API — responses and errors](../developers/api/responses-and-errors.md)
- [Reference — troubleshooting](troubleshooting.md)
