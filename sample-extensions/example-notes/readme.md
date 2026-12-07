# Example Notes

An example Smart License Server extension that owns a database table and
uses the lifecycle hooks:

- `register()` registers its table schema (`NotesSchema`) with the app's
  `SchemaRegistry`.
- `before_activation()` refuses to enable it when the database is not
  connected.
- `after_activation()` creates the `example_notes` table with
  `SchemaInstaller` and adds a first note.
- `after_deactivation()` is where it would stop background work; it keeps
  the notes.
- `uninstall()` drops the table when the extension is removed.

When enabled, `/example-notes` lists the notes as JSON. Every query goes
through the query builder, so it works on MySQL, PostgreSQL and SQLite.

See [../README.md](../README.md) to build, install and try it.
