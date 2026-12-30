# Managing licenses

**My licenses** lists every license linked to your account. Licenses are linked when issued to your account, or to your verified email address.

## The license list

Each license shows its key, service ID, app, status, activation count, and expiry. You can filter by status, application, or search term.

![Client dashboard: the My licenses list with keys, service IDs, and statuses](../assets/screenshots/client-05-my-licenses.png)

Click a license to see its details:

- License key and service ID (copy buttons).
- License document (download).
- Activated sites and the activation limit.
- Activation history.
- Expiry date and whether renewal is available.

## What you can do with your licenses

| Action | What it does |
|---|---|
| **Deactivate** | Deactivates the license, freeing all its activations. You cannot reactivate it yourself — an application owner must do that. |
| **Free a single site via the API** | The public REST API lets anyone with the license key and service ID remove (uninstall) a single activated site: `POST /smliser/v1/license-uninstallation`. No site-secret or app-owner approval is required. This is separate from the client dashboard, where you cannot free a single site. |
| **Stop automatic renewal** | On a recurring tier, stops the subscription from renewing. The license keeps working to its end. |
| **Renew** | On a non-recurring tier, starts a checkout for the same tier to extend the license by one term. |
| **Download the license document** | Downloads a `.txt` file with the key, service ID, and terms. |

A license holder sees licenses read-only in the client dashboard: you cannot free a single site or reactivate a license from the dashboard. Those are application-owner actions. Through the public REST API, however, anyone with the license key and service ID may uninstall (free) a licensed site.

## Expiration and renewals

A license with a term ends on its expiry date. Before or after it ends:

- **Manual renewal** — choose **Renew** in **My licenses**. A checkout for the same tier extends the same license by one term from its end (or from the payment date if it has already ended).
- **Automatic renewal** — on a recurring tier, the provider bills you every term. Stop it from **My licenses** → **Stop automatic renewal**.

A refund revokes the license. An administrator can reinstate it.

## License statuses

| Status | Meaning |
|---|---|
| **active** | Valid; can be activated. |
| **expired** | End date has passed. |
| **lifetime** | No expiry. |
| **inactive** | Not currently active. |
| **pending** | Awaiting payment or confirmation. |
| **suspended** | Temporarily disabled. |
| **revoked** | Revoked for good. |
| **deactivated** | Deactivated; activations freed. |

## Related guides

- [Activation](activation.md)
- [Downloads](downloads.md)
- [Account](account.md)
