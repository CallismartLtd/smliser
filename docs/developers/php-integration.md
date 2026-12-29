# PHP integration

Integrate an external PHP application with Smart License Server: validate licenses, activate and deactivate them, check release information, and download packages.

Integration happens over the **versioned REST API**. Your application sends HTTP requests to the license server and interprets JSON responses. You do not need to install Smart License Server's PHP libraries in your client application.

## The REST API root

The API lives at `https://your-license-server/smliser/v1/...` (the exact prefix is the REST namespace; the downloads and repository URLs are set in **Settings → Routes**).

All requests are JSON. Authentication and authorization depend on the endpoint:

- **Repository and release queries** (GET) are open or lightly guarded.
- **License activation, validity test, deactivation, uninstallation, download token exchange** require the license key and service ID.
- **Licensing API** (issue, read, change licenses) requires a service account authorized to work on the application.

## cURL examples

### Validate a license

```bash
curl -X POST https://your-license-server/smliser/v1/license-validity-test/software/my-app \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

### Activate a license on a domain

```bash
curl -X POST https://your-license-server/smliser/v1/license-activation/software/my-app \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

### Deactivate a license

```bash
curl -X POST https://your-license-server/smliser/v1/license-deactivation \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123",
    "domain": "https://customer.example.com"
  }'
```

### Download a licensed package

Exchange the license key and service ID for a short-lived download token:

```bash
curl -X POST https://your-license-server/smliser/v1/download-token/software/my-app \
  -H "Content-Type: application/json" \
  -d '{
    "license_key": "SMLISER-ABCD-EFGH",
    "service_id": "site-123"
  }'
```

The response includes a signed download URL. Use it to fetch the package.

## PHP examples

### Validate a license with PHP

```php
<?php
$server = 'https://your-license-server';
$appType = 'software';
$appSlug = 'my-app';

$payload = json_encode([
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

if ($httpCode === 200 && !empty($result['valid'])) {
    // The license is valid on this domain.
} else {
    // The license is not valid: check $result['message'] or $result['error'].
}
```

### Activate a license

```php
<?php
$payload = json_encode([
    'license_key' => 'SMLISER-ABCD-EFGH',
    'service_id'  => 'site-123',
    'domain'      => 'https://customer.example.com',
]);

$ch = curl_init("{$server}/smliser/v1/license-activation/{$appType}/{$appSlug}");
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

$response = curl_exec($ch);
```

## Error handling

API errors return JSON with `success: false`, a `message`, and an HTTP status code (400 bad input, 401 sign-in needed, 403 not allowed, 404 not found, 409 conflict, 410 not for sale, 503 provider unavailable). Always check the HTTP status and the message.

## What you can integrate

| Workflow | Endpoint |
|---|---|
| Validate a license on a domain | `POST /smliser/v1/license-validity-test/{app_type}/{app_slug}` |
| Activate a license | `POST /smliser/v1/license-activation/{app_type}/{app_slug}` |
| Deactivate a license | `POST /smliser/v1/license-deactivation` |
| Uninstall (free) a site | `POST /smliser/v1/license-uninstallation` |
| Exchange for a download token | `POST /smliser/v1/download-token/{app_type}/{app_slug}` |
| Query the repository | `GET /smliser/v1/repository` |
| Get one application | `GET /smliser/v1/repository/{app_type}/{app_slug}` |
| Get a release | `GET /smliser/v1/repository/{app_type}/{app_slug}/release` |

## Authentication

Most client-facing endpoints use the license key and service ID rather than a separate API token. The Licensing API (issuing and changing licenses) authenticates with a service account. See [REST API → Authentication](api/authentication.md).

## Related guides

- [REST API](api/index.md)
- [REST API — licensing](api/licensing.md)
- [REST API — releases and downloads](api/releases-and-downloads.md)
- [REST API — examples](api/examples.md)
