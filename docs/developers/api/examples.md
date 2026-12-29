# REST API — Examples

Working cURL and PHP examples for the most common API flows. Replace `https://your-license-server` with your installation's URL, and use real license keys, service IDs, domains, and API keys.

## Prerequisites

- The API requires HTTPS (unless you are on a local development copy with a plain-HTTP localhost address).
- Browser requests need a valid CSRF header and a signed-in session.
- Service-account requests need `Authorization: Bearer <api key>`.

## 1. Validate a license on a domain

**cURL**

```bash
curl -X POST https://your-license-server/smliser/v1/license-validity-test/software/my-app \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

**PHP**

```php
<?php
$server   = 'https://your-license-server';
$appType  = 'software';
$appSlug  = 'my-app';
$payload  = json_encode([
    'license_key' => 'SMLISER-ABCD-EFGH',
    'service_id'  => 'site-123',
    'domain'      => 'https://customer.example.com',
]);

$ch = curl_init("{$server}/smliser/v1/license-validity-test/{$appType}/{$appSlug}");
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$result = json_decode($response, true);
$valid  = ($httpCode === 200 && !empty($result['valid']));
```

## 2. Activate a license on a domain

**cURL**

```bash
curl -X POST https://your-license-server/smliser/v1/license-activation/software/my-app \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

## 3. Deactivate a license

**cURL**

```bash
curl -X POST https://your-license-server/smliser/v1/license-deactivation \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

## 4. Uninstall (free) a licensed site

**cURL**

```bash
curl -X POST https://your-license-server/smliser/v1/license-uninstallation \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

## 5. Download a licensed package

Exchange the license key and service ID for a short-lived download token, then fetch the signed URL.

**cURL**

```bash
# Step 1: get the download token
curl -X POST https://your-license-server/smliser/v1/download-token/software/my-app \
  -H "Content-Type: application/json" \
  -d '{"license_key":"SMLISER-ABCD-EFGH","service_id":"site-123"}'

# Step 2: use the download_url from the response to fetch the package
curl -LO "<download_url_from_step_1>"
```

**PHP**

```php
<?php
$server   = 'https://your-license-server';
$appType  = 'software';
$appSlug  = 'my-app';
$payload  = json_encode([
    'license_key' => 'SMLISER-ABCD-EFGH',
    'service_id'  => 'site-123',
]);

$ch = curl_init("{$server}/smliser/v1/download-token/{$appType}/{$appSlug}");
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

$response = json_decode(curl_exec($ch), true);
curl_close($ch);

$downloadUrl = $response['download_url'] ?? null;
if ($downloadUrl) {
    file_put_contents('my-app.zip', file_get_contents($downloadUrl));
}
```

## 6. Issue a license from a remote store

Authenticate with a service account.

**cURL**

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

## 7. Query the repository

```bash
curl "https://your-license-server/smliser/v1/repository?search=my-app&limit=10"
```

## 8. Get one application

```bash
curl "https://your-license-server/smliser/v1/repository/software/my-app"
```

## Error handling

Always check the HTTP status code and the JSON `message`/`error` field. Common errors:

| Status | Typical cause |
|---|---|
| `400` | Missing or invalid argument. |
| `401` | Invalid or missing bearer token. |
| `403` | Not allowed, or HTTPS required. |
| `404` | Resource not found, or not visible to the caller. |
| `409` | Conflict (for example, an older package version without `force`). |
| `410` | The tier is not for sale. |
| `503` | A provider lookup failed; retry may succeed. |

## Related guides

- [REST API](../../index.md)
- [REST API — endpoints](endpoints.md)
- [REST API — licensing](licensing.md)
- [REST API — releases and downloads](releases-and-downloads.md)
- [PHP integration](../php-integration.md)
