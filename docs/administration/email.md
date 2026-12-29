# Email

Configure how Smart License Server sends outgoing email: license deliveries, purchase confirmations, password resets, email verifications, notifications, and reports.

## Where email is configured

Email settings live in two places:

| Place | What it sets | Stored in |
|---|---|---|
| `.env` | Startup defaults and fallback: provider, SMTP/API credentials, sender name and address. | `.env` (the application folder) |
| **Settings → Email** | The active provider, default sender, and provider-specific settings. | Database (secrets go to `.env`) |

The `.env` provider and credentials are the startup defaults and the fallback. Administrators can choose other providers under **Settings → Email**, and the `.env` values are used again if those stop working.

Saving a provider under **Settings → Email** writes its secrets (password, API key, token, AWS keys) to `.env`, never to the database, so the web server must be able to write `.env`. Its other settings go to the database; until they are first saved there, the provider's `.env` entries are used.

## Supported providers

| Provider | `.env` identifier | Required credentials |
|---|---|---|
| PHP Mail | `php_mail` | None |
| SMTP | `smtp` | `SMLISER_SMTP_HOST`, `SMLISER_SMTP_PORT`, `SMLISER_SMTP_USERNAME`, `SMLISER_SMTP_PASSWORD` |
| Brevo | `brevo` | `SMLISER_BREVO_API_KEY` |
| SendGrid | `sendgrid` | `SMLISER_SENDGRID_API_KEY` |
| Mailgun | `mailgun` | `SMLISER_MAILGUN_API_KEY`, `SMLISER_MAILGUN_DOMAIN` |
| Postmark | `postmark` | `SMLISER_POSTMARK_SERVER_TOKEN` |
| Resend | `resend` | `SMLISER_RESEND_API_KEY` |
| Amazon SES | `amazon_ses` | `SMLISER_AWS_ACCESS_KEY_ID`, `SMLISER_AWS_SECRET_ACCESS_KEY`, `SMLISER_AWS_DEFAULT_REGION` |

Only fill in the block matching the provider you chose; the rest can stay blank.

## Configuring a provider

### From `.env`

Set `SMLISER_EMAIL_PROVIDER` to the provider's identifier and fill in that provider's block. For example, for SMTP:

```
SMLISER_EMAIL_PROVIDER=smtp
SMLISER_SMTP_HOST=smtp.example.com
SMLISER_SMTP_PORT=587
SMLISER_SMTP_USERNAME=…
SMLISER_SMTP_PASSWORD=…
SMLISER_SMTP_ENCRYPTION=tls
SMLISER_SMTP_FROM_ADDRESS=noreply@example.com
SMLISER_SMTP_FROM_NAME=Smart License Server
```

`SMLISER_SMTP_ENCRYPTION` is `ssl` (implicit TLS, usually port 465), `starttls` (usually 587), `tls` (implicit on 465, STARTTLS on other ports), or `none`. Defaults: port `587`, encryption `tls`.

### From Settings → Email

1. Open **Settings → Email**.
2. Choose the default provider from the list.
3. Set the default from name, from address, and reply-to address.
4. Click a provider card to configure its settings (API keys, host, port, credentials).
5. Save. Secrets are written to `.env`.

## Testing delivery

From **Settings → Email**, use **Send test email** to confirm the provider works before you rely on it for license deliveries and purchase confirmations.

## Email templates

Email templates control the content of outgoing messages: license delivery, purchase confirmation, password reset, email verification, purchase review, and more. From **Settings → Email → Email templates**, you can:

- Preview each template.
- Enable or disable a template.
- Edit a template's subject and body.
- Reset a template to its default.

Templates are rendered in the recipient's language (or the site language when there is no recipient). See [Settings › Email templates](../settings/email-templates.md).

## Troubleshooting

| Symptom | Likely cause | Resolution |
|---|---|---|
| Emails not arriving | No provider configured, or PHP `mail()` is unreliable. | Configure an SMTP or API provider and send a test email. |
| Test email fails | Wrong credentials, host, or port. | Check the provider settings and `.env` credentials. |
| `.env` not writable | Secrets can't be saved when configuring a provider in the UI. | Make `.env` writable by the web server user, or set credentials in `.env` directly. |
| Emails in the wrong language | Template rendered in the site language instead of the recipient's. | Use `smliser_user_locale()` for user-specific templates. |

## Related guides

- [Settings — email](../settings/email.md)
- [Settings — email templates](../settings/email-templates.md)
- [Internationalization (i18n)](../developers/i18n.md)
- [Reference — environment variables](../reference/environment-variables.md)
