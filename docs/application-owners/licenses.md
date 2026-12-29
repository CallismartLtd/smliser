# Licenses

Application owners manage the licenses issued for their applications from the client dashboard (**Apps → your app → App licenses**) or, for every application, from the admin dashboard (**Admin → Licenses**).

## What an application owner can do with licenses

Each action is checked against the owner's role:

| Action | Needed capability |
|---|---|
| Issue a license by hand | `monetization.license.issue` + `.create` |
| Edit licensee, sites, dates, features | `monetization.license.update` + `.issue` |
| Reactivate, suspend, unsuspend a license | `monetization.license.update` |
| Free an activated site | `monetization.license.uninstall_domain` |
| Revoke a license for good | `monetization.license.revoke` |
| Delete a license | `monetization.license.delete` |

A license holder (customer) sees licenses read-only in the client dashboard and may only deactivate the whole license; they cannot free a single site or reactivate it from the dashboard. Those are application-owner actions. Through the **public REST API**, however, anyone with the license key and service ID may uninstall (free) a licensed site: `POST /smliser/v1/license-uninstallation`. No site-secret is required.

## Issuing a license by hand

1. Open the application's page → **App licenses**.
2. Click **Issue a license**.
3. Choose the pricing tier the license is based on.
4. Enter the **licensee email** — the license is delivered to this address. If a verified account owns that address, the license is linked to it from the start.
5. Optionally enter the licensee's name.
6. The **service ID** is generated when empty; it is the ID the customer's sites activate the license with, together with the license key.
7. Set the start date and end date, or leave them to follow the tier's term.
8. Set the activation limit (how many sites the license can activate on).
9. Click **Issue**.

The license key is **generated, never typed**. Copy it and send it to the customer.

## License statuses

| Status | Meaning |
|---|---|
| **active** | The license is valid and can be activated. |
| **expired** | The license's end date has passed. |
| **lifetime** | The license has no expiry. |
| **inactive** | The license is not currently active. |
| **pending** | The license is awaiting payment or confirmation. |
| **suspended** | The license is temporarily disabled. |
| **revoked** | The license has been revoked for good. |
| **deactivated** | The license has been deactivated (activations freed). |

## Activations

An activation is a record that a license is active on a particular site (domain). The number of activations cannot exceed the license's activation limit.

- Application owners can **free an activated site** (remove one activation) and **reactivate** a deactivated license.
- License holders can **deactivate** a license (freeing all its activations) but cannot free a single site or reactivate.

## License document

Each license has a downloadable license document (`.txt`) containing the key, service ID, and terms. The license holder can download it from **My licenses**.

## License history

A license's activation history shows activation, deactivation, and uninstallation events. Application owners view it on the license's page; license holders view it on **My licenses → license → history**.

## Related guides

- [Publishing](publishing.md)
- [License holders — managing licenses](../license-holders/managing-licenses.md)
- [License holders — activation](../license-holders/activation.md)
- [Users and permissions](../administration/users-and-permissions.md)
