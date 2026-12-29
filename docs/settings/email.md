# Email settings

**Settings → Email** chooses the email provider, sets the default sender identity, and manages email templates.

## Default email provider

Choose the provider used for all outgoing system emails: license deliveries, purchase confirmations, password resets, email verifications, notifications, and reports.

Configure individual providers using the cards below the default selector. Only fill in the block matching the provider you chose; the rest can stay blank.

## Default sender

| Field | Meaning |
|---|---|
| **Default From Name** | Sender name used in outgoing emails when the active provider does not have a From Name configured. |
| **Default From Address** | Sender email address used in outgoing emails when the active provider does not have a From Email configured. |
| **Default Reply-To Address** | Replies are sent here. Leave blank to use the sender address. |

## Provider configuration

Click a provider card to configure its settings:

| Provider | Identifier | Required credentials |
|---|---|---|
| PHP Mail | `php_mail` | None |
| SMTP | `smtp` | Host, port, username, password, encryption, from address, from name |
| Brevo | `brevo` | API key |
| SendGrid | `sendgrid` | API key |
| Mailgun | `mailgun` | API key, domain |
| Postmark | `postmark` | Server token |
| Resend | `resend` | API key |
| Amazon SES | `amazon_ses` | AWS access key ID, secret access key, default region |

Saving a provider writes its secrets (password, API key, token, AWS keys) to `.env`, never to the database, so the web server must be able to write `.env`. Its other settings go to the database; until they are first saved there, the provider's `.env` entries are used.

## Testing delivery

Use **Send test email** to confirm the provider works before you rely on it for license deliveries and purchase confirmations.

## Email templates

Templates control the content of outgoing messages. From **Settings → Email → Email templates**, you can preview, enable, disable, edit, and reset each template. Templates are rendered in the recipient's language (or the site language when there is no recipient).

See [Settings — email templates](email-templates.md) and [Administration — email](../administration/email.md).

## Related guides

- [Administration — email](../administration/email.md)
- [Settings — email templates](email-templates.md)
- [Internationalization (i18n)](../developers/i18n.md)
