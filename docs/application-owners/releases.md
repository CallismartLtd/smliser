# Releases

A **release** is a published version of an application. It consists of a main package file (`.zip`) and optional artifacts (checksums, signatures, release notes).

## What a release contains

| Part | Meaning |
|---|---|
| **Main package** | The `.zip` file customers download when they activate a license. Required. |
| **Artifacts** | Optional additional files: `.sha256` checksums, signatures, release notes, documentation. |

## Uploading the main package

Upload the package from the application's page → **Artifacts**. The first upload becomes the application's current package. Later uploads replace it.

When you upload a package whose `app_version` is older than the current version, the upload is refused unless you set `force` to `true`.

## Artifacts

Artifacts are files released alongside the main package:

- Checksum files (`.sha256`) so customers can verify the download.
- Signatures (`.sha256.sig`) for signed releases.
- Release notes or documentation.

Upload, replace (PUT), or delete artifacts from the application's page → **Artifacts**. The main package is listed first; other artifacts follow.

## Versioning

Each release has a version. For WordPress plugins and themes, the version is extracted from `readme.txt` and `style.css`. Custom applications define it in `app.json` or set it on upload.

## Publishing a release

A release is "published" when its package is uploaded and the application's status is **active**. To sell the release, add at least one active **pricing tier** (see [Publishing](publishing.md)).

## Downloads

Customers download the package through:

- The application's repository page (public downloads page).
- The client dashboard (app owners download their own apps).
- A signed download URL (license holders, via the download token exchange on the REST API).

## Related guides

- [Packages and assets](packages-and-assets.md)
- [Publishing](publishing.md)
- [Application metadata](application-metadata.md)
