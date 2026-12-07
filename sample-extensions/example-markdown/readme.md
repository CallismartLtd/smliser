# Example Markdown

An example Smart License Server extension that ships Composer libraries.
When enabled it adds a public page at `/example-markdown/hello`, rendered with
[Parsedown](https://github.com/erusev/parsedown).

- `composer.json` requires `erusev/parsedown` (the app does not ship it, so
  the app loads this extension's copy) and `psr/log ^3.0` (the app ships it,
  so this extension shares the app's copy).
- `sample-extensions/build` runs `composer install --no-dev` here before it
  zips the folder, so the package holds `vendor/`.
- The extension never loads `vendor/autoload.php`: the app reads
  `vendor/composer/installed.json` and loads the classes itself. See
  "Libraries" in `docs/extensions.md`.

See [../README.md](../README.md) to build, install and try it.
