# REST API — Licensing

The Licensing API lets a remote store (WooCommerce, a custom shop) sell pricing tiers and issue licenses. It authenticates with a service account (`Authorization: Bearer <api key>`). A store can only see and change the licenses it issued.

## Workflow

1. Create a service account for the app's owner (**Admin → Accounts → Service accounts**) and give its key to the store. The account must be allowed to work on the app.
2. On a tier, tick **Remote store**, choose that service account, and give the store's product link and price (both only for display on the checkout page).
3. When the store confirms a sale, it calls `POST /smliser/v1/licensing/licenses` with its service account, the tier ID, and its own order reference. The server issues the license from the tier's template.
4. The store later renews, suspends, or revokes it with the same API.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/smliser/v1/licensing/tiers` | The tiers this store can issue from (those with an offer for its service account). |
| `POST` | `/smliser/v1/licensing/licenses` | Issue a license: `tier_id`, `external_ref`, `licensee_email`, `licensee_name`, optional `service_id` and `starts_at`. Issuing again with the same `external_ref` returns the license already issued. |
| `GET` | `/smliser/v1/licensing/licenses?external_ref=` | Find a license by sale reference. |
| `GET` | `/smliser/v1/licensing/licenses/{license_id}` | Read one license the store issued. |
| `PATCH` | `/smliser/v1/licensing/licenses/{license_id}` | Change a license: `max_allowed_domains`, `features`, `end_date`, `status`. `"revoked"` needs `monetization.license.revoke`. |

## What the server guarantees

These hold for every license issued through the Licensing API:

1. **Issuing again with the same provider reference returns the same license** — a repeated request never issues twice.
2. **The licensee email is required** — the license is delivered to it.
3. **A license issued before the tier's start date starts on it** — otherwise it starts now (or at the tier's start date, whichever is later).
4. **The license follows the tier** — the tier's terms (term, sites, features, start date) are copied onto the license.

## cURL example: issue a license

```bash
curl -X POST https://your-license-server/smliser/v1/licensing/licenses \
  -H "Authorization: Bearer <service-account-api-key>" \
  -H "Content-Type: application/json" \
  -d '{
    "tier_id": 42,
    "external_ref": "order-1001",
    "licensee_email": "buyer@example.com",
    "licensee_name": "Buyer Name"
  }'
```

## PHP example: issue a license

```php
<?php
$server = 'https://your-license-server';
$apiKey = '<service-account-api-key>';

$payload = json_encode([
    'tier_id'        => 42,
    'external_ref'   => 'order-1001',
    'licensee_email' => 'buyer@example.com',
    'licensee_name'  => 'Buyer Name',
]);

$ch = curl_init("{$server}/smliser/v1/licensing/licenses");
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Authorization: Bearer ' . $apiKey,
    'Content-Type: application/json',
]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$result = json_decode($response, true);

if ($httpCode === 200 && !empty($result['success'])) {
    // License issued: $result['license'] holds the license data.
} else {
    // Check $result['message'] or $result['error'].
}
```

## Related guides

- [REST API — endpoints](endpoints.md)
- [REST API — authentication](authentication.md)
- [Application owners — publishing](../../application-owners/publishing.md)
- [Users and permissions — service accounts](../../administration/users-and-permissions.md)
