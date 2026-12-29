# Routes settings

**Settings → Routes** sets the URL prefixes of the admin dashboard, client dashboard, repository, downloads, and sign-in pages.

Each prefix is the URL segment that appears before the corresponding section. For example:

- Admin URL prefix: `smliser-admin` → `https://example.com/smliser-admin/`
- Client Dashboard URL prefix: `client-dashboard` → `https://example.com/client-dashboard/`
- Repository URL prefix: `repository` → `https://example.com/repository/`
- Downloads URL prefix: `downloads` → `https://example.com/downloads/`
- Authentication URL prefix: `auth` → `https://example.com/auth`

## What changing a prefix does

Changing a prefix moves every URL for that section. Existing links, bookmarks, and search-engine indexes to the old prefix stop working. Choose prefixes carefully before you go live, and set up redirects if you change them later.

## Fields

| Field | Meaning | Example |
|---|---|---|
| **Admin URL Prefix** | The segment before the admin dashboard. | `smliser-admin` |
| **Client Dashboard URL Prefix** | The segment before the client dashboard. | `dashboard` |
| **Repository URL Prefix** | The segment before repository pages. | `repository` |
| **Downloads URL Prefix** | The segment before download pages. | `downloads` |
| **Authentication URL Prefix** | The segment before sign-in/sign-up pages. | `auth` |

## Web server considerations

Only `public/` should be reachable from the web. Prefixes are handled by the application router, not by separate folders or `.htaccess` rules.

- **Apache / LiteSpeed:** the `.htaccess` file sends every request into `public/`. Prefixes work automatically once the document root is set.
- **nginx / Caddy:** use `server/nginx.conf` or `server/Caddyfile`, with the document root set to `…/smart-license-server/public`. Prefixes work automatically.

## Verifying the configuration

After saving, open each section at its new prefix:
- `https://your-domain/<admin-prefix>/`
- `https://your-domain/<client-dashboard-prefix>/`
- `https://your-domain/<repository-prefix>/`

Each should load the corresponding page.

## Related guides

- [Administration — dashboard](../administration/dashboard.md)
- [Reference — environment variables](../reference/environment-variables.md)
