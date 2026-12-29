# Advanced — Security hardening

Harden a Smart License Server installation for production.

## Transport

- Serve the site over HTTPS. The REST API requires it.
- Set `SMLISER_APP_URL` to the HTTPS URL.
- The admin dashboard, client dashboard, and checkout all use CSRF middleware on state-changing requests.

## Secrets

- Never commit `.env` to version control.
- Restrict `.env` to the application user (e.g. `chmod 600`).
- Generate `SMLISER_SECRET`, `SMLISER_SALT`, and `SMLISER_CLI_API_KEY` with `openssl rand -base64 48`. Never reuse them across installations.
- Never change `SMLISER_SECRET` or `SMLISER_SALT` on a live site: sessions, tokens, license activations, and stored secrets depend on them.

## Filesystem

- Only `public/` should be reachable from the web.
- `storage/`, `system/`, and `.env` must be outside the web root or blocked by the web server configuration.
- Make `storage/` writable only by the application user.
- Keep PHP extensions to the minimum you need (`dom`, `filter`, `iconv`, `mbstring`, `openssl`, `sodium`, `zip` are required).

## API

- The REST API requires HTTPS (403 otherwise, except local development on localhost).
- Service accounts (bearer tokens) are for remote stores and scripts. Give each service account only the access it needs, and allow it to work on specific applications only.
- Foreign or unknown records answer 404; missing capability answers 403.

## Access control

- The admin dashboard is for platform roles only (`system_admin`, `security_admin`, `repository_admin`, `support_agent`). Organization roles never honour `admin.*` capabilities.
- Anything not listed in `AdminAreas` is the system administrator's alone (fail closed).
- Each admin action needs its own capability, plus `admin.all_owners` to work on another owner's records.
- Use `Principal::acts_for_every_owner()` to work on another owner's records, never `is('system_admin')` directly.

## Email

- Configure a real provider for production; do not rely on PHP `mail()` for security-sensitive messages (password resets, license deliveries).
- Protect the administration and support email addresses.

## Monitoring

- **Tools → Site Health** and **Tools → System Diagnostics** check the setup.
- Review `storage/logs/error.log` regularly.
- Monitor background processing (**Tools → Background Processing**) so security-related emails and expiry reminders run.

## Related guides

- [Administration — dashboard](../administration/dashboard.md)
- [Administration — users and permissions](../administration/users-and-permissions.md)
- [Getting started — installation](../getting-started/installation.md)
- [Advanced — production deployment](deployment.md)
