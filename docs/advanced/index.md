# Advanced guides

Advanced technical guides for implemented extension and deployment capabilities.

| Guide | What it covers |
|---|---|
| [Payment providers](payment-providers.md) | Writing a custom on-site payment provider (the `OnsiteProviderInterface` contract, widgets, webhooks, subscriptions). |
| [Email providers](email-providers.md) | Writing a custom email provider (`EmailProvidersRegistry`). |
| [Cache adapters](cache-adapters.md) | Writing a custom cache adapter (`CacheAdapterRegistry`). |
| [Production deployment](deployment.md) | Web server setup, HTTPS, `.env` protection, database, background processing, email, updates, file permissions. |
| [Security hardening](security-hardening.md) | Transport, secrets, filesystem, API, access control, email, monitoring. |
| [Performance and scaling](performance.md) | Cache adapters, PHP, background processing, database, assets, monitoring. |

These guides cover only capabilities that exist in the application. Do not use them for hypothetical extension interfaces.

## Related guides

- [Extensions](../developers/extensions.md)
- [Themes](../developers/themes.md)
- [Host environments](../developers/host-environments.md)
- [CLI](../developers/cli.md)
- [Reference — environment variables](../reference/environment-variables.md)
