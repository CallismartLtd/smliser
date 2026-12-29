# Email templates

**Settings → Email → Email templates** controls the content of outgoing messages: license deliveries, purchase confirmations, password resets, email verifications, notifications, and reports.

## Managing templates

From the template list you can:

- **Preview** a template to see how it renders.
- **Enable or disable** a template. Disabled templates are not sent.
- **Edit** a template's subject and body.
- **Reset** a template to its default.

## Template languages

Templates are rendered in the recipient's language:

- Templates addressed to a known user render in that user's language.
- Other templates render in the site language.

The translator falls back through the installed catalogs: a missing string is shown in English.

## Editing a template

1. Open **Settings → Email → Email templates**.
2. Click a template to open its editor.
3. Edit the subject and body. You can use placeholders such as the license key, service ID, app name, and tier name — the template's documentation lists the available placeholders.
4. Preview the rendered email.
5. Save.

Use the email editor's full-screen option if you prefer a larger editing area; your preference is saved in your user settings.

## Testing

Use **Send test email** (Settings → Email) to confirm delivery works after editing templates. Preview a template to check its content before sending it to real customers.

## Related guides

- [Settings — email](email.md)
- [Administration — email](../administration/email.md)
- [Internationalization (i18n)](../developers/i18n.md)
