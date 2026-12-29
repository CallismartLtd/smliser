# Downloads

Download the software you have licensed, plus your license documents.

## Downloading licensed software

From **My licenses → the license → Download**, you can download:

- The application's package (`.zip`).
- Any artifacts the application owner published (checksums, release notes, documentation).

Your license must be active and within its activation limit to download. Each download is tied to your license key and service ID.

## Downloading the license document

Each license has a downloadable **license document** (`.txt`) containing:

- The license key.
- The service ID.
- The license terms.

Download it from the license's details page on **My licenses**.

## Download links and tokens

Downloads are served through signed links. The REST API provides a **download token exchange**: you send your license key and service ID and receive a short-lived download token, which your client uses to fetch the signed download URL. See [Developers — REST API — Licensing → Download token exchange](../developers/api/licensing.md).

## Related guides

- [Managing licenses](managing-licenses.md)
- [Activation](activation.md)
- [Developers — REST API — Licensing](../developers/api/licensing.md)
