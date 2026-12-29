# Packages and assets

Packages are the downloadable files your customers install. Assets are the images that describe your application on its repository page.

## Packages

The main package is a `.zip` file. Upload it from the application's page → **Artifacts**. The package is the file customers download when they activate a license.

### Package requirements

- Format: `.zip`.
- The version is read from the package (WordPress plugins/themes from `readme.txt`/`style.css`; custom apps from `app.json`).
- A package whose version is older than the current version is refused unless you set `force` to `true`.

### Maximum upload size

The largest upload size in bytes is shown on the upload screen (`\smliser_max_upload_size()`). If your package exceeds it, increase `upload_max_filesize` and `post_max_size` in PHP, or split the release into artifacts.

## Artifacts

Artifacts are optional additional files released alongside the main package:

- Checksum files (`.sha256`) for download verification.
- Signatures (`.sha256.sig`).
- Release notes, documentation, or other files.

Upload, replace (PUT), or delete artifacts from the application's page → **Artifacts**.

## Assets

Assets describe the application visually. Each asset type has naming rules:

| Asset | Naming rule |
|---|---|
| **Icon** | One image; named from the allowed icon names. |
| **Banner** | One image; named from the allowed banner names. |
| **Cover** | One image; delete the current one to upload another. |
| **Screenshot** | Numbered in the order added; name a file `screenshot-2` to give it that place. |

Upload assets from the application's page → **Assets**.

### Asset types by application type

| Asset | Software | WordPress Plugin | WordPress Theme |
|---|---|---|---|
| Icon | ✓ | ✓ | ✓ |
| Cover | ✓ | ✓ | ✓ |
| Banner | | ✓ | ✓ |
| Screenshot | ✓ | ✓ | One image |

For WordPress themes, "screenshot" is a single image; for other types, screenshots are numbered.

## The extension-card and theme-card preview convention

Extensions and themes look for a preview image in their `assets/` directory, in this order: `screenshot.png`, `screenshot.jpg`, `screenshot.webp`, `screenshot.svg`. The first file found is shown on the installed card.

## Related guides

- [Application metadata](application-metadata.md)
- [Releases](releases.md)
- [Publishing](publishing.md)
