# REST API authentication

Smart License Server's REST API authenticates requests in one of three ways (first match wins):

1. **Browser session** — a valid CSRF header and a signed-in session cookie.
2. **Service account** — an `Authorization: Bearer <api key>` header.
3. **Guest** — no principal; each route's guard decides what guests may do.

## 1. Browser session

A browser request authenticates when it sends:

- A valid CSRF token in the `X-CSRF-Token` header (or a `_token` field), and
- A signed-in session cookie.

A cookie alone is never enough: another site cannot make a signed-in browser call the API. This is how the admin dashboard and client dashboard call their own JSON actions.

The CSRF token comes from the page's form or meta tag; the default theme's `smliserFetch()` sends the header automatically.

## 2. Service account

Send the service account's API key as a bearer token:

```bash
curl https://your-license-server/smliser/v1/licensing/tiers \
  -H "Authorization: Bearer <service-account-api-key>"
```

Service accounts are created in **Admin → Accounts → Service accounts** or **Client dashboard → Apps → an app → Monetization**. A remote store uses its service account key to call the Licensing API. The service account must be allowed to work on the application (`ServiceAccount::may_work_on_app()`).

## 3. Guest

Requests without credentials continue as guests. Each route's guard decides what guests may do. For example, repository queries (`GET /smliser/v1/repository`) are readable by guests, while license activation requires a license key and service ID in the request body.

## Errors

| Status | Meaning |
|---|---|
| `401` | Presented credentials failed (invalid bearer token). |
| `403` | The authenticated principal is not allowed to perform the action. |
| `400` | The request is malformed or missing required arguments. |

## Related guides

- [REST API](../../index.md)
- [Licensing API](licensing.md) (service accounts)
- [Application owners — monetization](../../application-owners/publishing.md) (service accounts)
- [Users and permissions](../../administration/users-and-permissions.md) (service accounts)
