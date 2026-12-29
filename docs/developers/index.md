# Developers

This section is for people integrating with and extending Smart License Server: the REST API, PHP integrations, extensions, themes, host environments, page slots, internationalization, and the command line.

```text
Architecture      How the application is built and where to extend it
PHP integration   Calling the server from an external PHP application
CLI               Command-line commands
Extensions        Add features without changing core code
Themes            Restyle the public pages
Host environments Run the server inside another application or framework
Page slots        Inject HTML into declared template locations
i18n              Translate the interface
REST API          Versioned API for licenses, apps, releases, downloads
```

## Keeping examples accurate

Every code example in this section was checked against the current source code. If an example mentions a class, method, route, or setting, it exists in the application. Nothing here is hypothetical.

## Where to start

- To integrate an external application with licenses, activations, and downloads: [PHP integration](php-integration.md) and [REST API](api/index.md).
- To add a payment provider, email provider, cache adapter, console command, or dashboard page: [Extensions](extensions.md).
- To restyle the public pages (home, repository, checkout, client dashboard): [Themes](themes.md).
- To run the server inside another application or framework: [Host environments](host-environments.md).
- To translate the interface or add a language: [i18n](i18n.md).
- To extend pages with HTML: [Page slots](../slots.md).
- To automate installation, updates, cache, queue, and extensions: [CLI](cli.md).

## Related guides

- [Application owners — registering applications](../application-owners/registering-applications.md)
- [License holders — activation](../license-holders/activation.md)
- [Reference — environment variables](../reference/environment-variables.md)
- [Reference — CLI commands](../reference/cli-commands.md)
