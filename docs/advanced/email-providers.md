# Advanced — Custom email providers

A custom email provider is a class in an extension, registered when the extension boots:

```php
EmailProvidersRegistry::instance()->add( AcmeMail::class );
```

It lives in `src/Email/` and follows the `EmailProviderInterface` contract from the `callismart/mail` package. The container builds it, so its constructor can ask for services.

## What a provider does

An email provider sends email. Smart License Server never holds messages itself; it asks the configured provider to deliver each message (license deliveries, purchase confirmations, password resets, notifications).

## Registering a provider

From the extension's `boot()`:

```php
use SmartLicenseServer\Email\EmailProvidersRegistry;

public function boot( Container $container ) : void {
    EmailProvidersRegistry::instance()->add( AcmeMail::class );
}
```

Core entries win: an extension can add but never replace a core provider.

## Configuration

Providers that need credentials expose a settings schema. The system administrator configures them under **Settings → Email**. Secrets (API keys, passwords, tokens) are written to `.env`, never to the database.

## Built-in providers

| Provider | Identifier |
|---|---|
| PHP Mail | `php_mail` |
| SMTP | `smtp` |
| Brevo | `brevo` |
| SendGrid | `sendgrid` |
| Mailgun | `mailgun` |
| Postmark | `postmark` |
| Resend | `resend` |
| Amazon SES | `amazon_ses` |

## Related guides

- [Extensions](../developers/extensions.md)
- [Settings — email](../settings/email.md)
- [Administration — email](../administration/email.md)
