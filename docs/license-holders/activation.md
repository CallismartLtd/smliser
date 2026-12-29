# Activation

Activation ties a license to a site (domain). The number of sites a license can be active on is its **activation limit**.

## Activating a license

On your site, you activate the license with its **license key** and **service ID**:

- The **license key** is the secret your site sends to activate the license.
- The **service ID** is the ID your site activates with, together with the license key.

Copy both from **My licenses** using the copy buttons.

Your site then calls the license server (for example through the REST API or an update client) to activate. Activation creates an activation record for the domain and counts against the license's activation limit.

If you reach the activation limit, you cannot activate another site until you deactivate one.

## Deactivating a license

From **My licenses → the license → Deactivate**, you can deactivate the license. This frees all its activations.

- You cannot free a single site yourself from the client dashboard; an application owner can.
- You cannot reactivate a deactivated license yourself; an application owner must do that.

### Freeing a single site via the public API

The public REST API lets anyone with the license key and service ID remove (uninstall) a single activated site:

```
POST /smliser/v1/license-uninstallation
```

Body: `license_key`, `service_id`, `domain`.

No site-secret or app-owner approval is required. This is separate from the client dashboard, where you can only deactivate the whole license. See [Developers — REST API — Licensing → Uninstall (free) a licensed site](../developers/api/endpoints.md#uninstall-free-a-license).

## Activation history

Each license's activation history shows activation, deactivation, and uninstallation events, with the domain and date. View it from the license's details page.

## For developers: validating and activating from your application

Your application validates and activates a license by calling the license server. See [Developers — REST API — Licensing](../developers/api/licensing.md) for the activation, deactivation, validity-test, and download-token endpoints.

## Related guides

- [Managing licenses](managing-licenses.md)
- [Downloads](downloads.md)
- [Developers — REST API — Licensing](../developers/api/licensing.md)
