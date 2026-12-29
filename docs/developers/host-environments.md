# Host environments

Smart License Server runs as a standalone application (`SmartLicenseServer\Environments\Application\ApplicationEnvironment`). The application stays pluggable: any other host (a framework, a CMS, a test harness) can run it by extending `SmartLicenseServer\Environment` and binding its own infrastructure into the container.

## The WordPress host was removed

The WordPress host was removed. Its last working version is at the tag `v0.4.9-wordpress-final` (branch `wordpress-final`), for reference.

**Hosting WordPress plugins and themes as application types is still fully supported.** This is separate from the removed WordPress host integration. The `wpplugin` and `wptheme` app types let you publish WordPress plugins and themes from Smart License Server; what was removed was the ability to run Smart License Server *inside* WordPress as a host.

## The rule

**Hosts provide infrastructure, never routes or pages.** A host binds ports (database, translator, settings storage, URLs, identity, …) and decides how the process starts. Every web request goes through `Environments\Application\Web\HttpDispatcher`: the admin dashboard, the client dashboard and its JSON actions, downloads, the public REST API, and the auth pages are all routes registered there. A host must not register its own routes, menus, page handlers, or request dispatchers, and must not branch the application code on which host is running (no `is_<host>()` checks in `src/`, `templates/`, or `themes/`). If a host needs different behaviour, add a port (an interface bound in the container) and let the host bind it.

## The `Environment` contract

`src/Environment.php` owns the dependency injection container. Its constructor is `final private`; an environment is created with `MyHost::create( RuntimeConfig $runtime )`. The constructor runs, in order:

1. `registerCoreDependencies()` and `registerCoreServices()`: the core defaults listed below.
2. `registerDependencies()`: the host's bindings. A binding registered here replaces the core default for the same id.
3. `validateEnvironment()`.
4. `I18n\TextDomain::install()` with the bound `TranslatorInterface`, so the global `smliser__()` helpers use the host's translator.

A host implements:

| Method | Required | What it does |
|---|---|---|
| `registerDependencies() : void` | yes | Bind the host's ports (see below) and anything the host needs. |
| `boot() : void` | yes | Finish bootstrap after all bindings exist (see "What `boot()` must do"). |
| `createDatabaseConfig() : ?DBConfigDTO` | yes | The database to connect to, or `null` when none is configured yet; `null` makes the application run on a `NullDBAdapter` placeholder. Called once (`databaseConfig()` caches it). |
| `validateEnvironment() : void` | no | Throw when a mandatory host binding or extension is missing. Default: no-op. |

`container()` and `runtime()` are provided.

## Ports a host must bind

The core has no default for these; the application cannot serve requests without them.

| Binding | Contract | Standalone implementation |
|---|---|---|
| `Contracts\URLManagerInterface` | Every URL the application prints (site, admin, client dashboard, assets, themes, extension assets, downloads, repository, uploads). Wrapped by `Core\URLManager`. | `Core\CoreURLManager` |
| `Security\Authentication\IdentityProviders\PasswordIdentityProviderInterface` | Sign-in, sign-up, password reset, sign-out (`authenticate()`, `logon()`, `signup()`, `reset_password()`, `logout()`, `logout_everywhere()`). | `Environments\Application\Auth\IdentityService` |
| `RESTAPI\RESTProviderInterface` | The REST versions and namespaces `HttpDispatcher` registers (`registerProvider()`). | `Environments\Application\Web\RestAPIProvider` |

## Ports with a core default (override when the host has its own)

| Binding | Core default |
|---|---|
| `Callismart\DBPrism\Adapters\Contracts\DatabaseAdapterInterface` | Chosen by `Schema\DatabaseAdapterRegistry` from `createDatabaseConfig()`'s driver (MySQL/MariaDB, PostgreSQL, SQLite); `NullDBAdapter` when the config is `null`. Wrapped by `Database`. |
| `Callismart\I18n\TranslatorInterface` | `I18n\TextDomain::translator()` reading `languages/` and `<storage>/languages`. A host that binds its own translator builds it with `TextDomain::translator()` (or gives it the default domain `smliser`), so calls without a domain find the application's strings. |
| `SettingsAPI\Providers\SettingsStorageInterface` | `SettingsAPI\Providers\Options` (database table). Wrapped by `SettingsAPI\Settings`. |
| `FileSystem\Adapters\FileSystemAdapterInterface` | `FileSystem\Adapters\DirectFileSystem`. Wrapped by `FileSystem\FileSystem`. |
| `Cache\Adapters\CacheAdapterInterface` | Chosen by `Cache\CacheAdapterRegistry` (APCu, Redis, Memcached, SQLite, runtime) from the settings. Wrapped by `Cache\Cache`. |
| `Core\Request` | `Request::createFromGlobals()`. |
| `Callismart\Background\Queue\Storage\JobStorageAdapterInterface` | `DatabaseJobStorageAdapter`. Wrapped by `JobQueue`, run by `QueueWorker` (all from `callismart/background`). |
| `Callismart\Mail\Mailer` (its `EmailProviderInterface`) | The provider selected in `Email\EmailProvidersRegistry`. The providers come from the `callismart/mail` package. |
| `HostedApps\Transfers\AppTransferRepository` | `DatabaseAppTransferRepository`. |
| `HostedApps\Transfers\AppTransferEvents` | `AppTransferNotifications`. |
| `Templates\TemplateLocator`, `Templates\TemplateDiscovery` | Core template lookup. |
| `Callismart\Http\HttpClient` | `HttpClient::auto_client()`. |

The core also registers the registries (`SchemaRegistry`, `DatabaseAdapterRegistry`, `CacheAdapterRegistry`, `HostedAppsRegistry`, `EmailProvidersRegistry`, `MonetizationRegistry`), `Guard`, `QueueWorker`, the email providers, `MDParser`, `HostResources` and `CallableResolver`. Any class the container can autowire needs no binding.

## Services that need the host's secrets or paths

These take scalar constructor arguments, so the container cannot autowire them; `ApplicationEnvironment::registerDependencies()` shows how to bind each:

- `Security\Authentication\PasswordResetToken`, `EmailVerificationToken`, `AuthenticationFactorManager` (the runtime `secret` and `salt`).
- `HostedApps\Storage\DirectoryAppStorage` and `AppStorage` (the repository directory and the app type folders).

## The web stack

`Environments\Application\Boot\WebBootstrapper` binds the web services: `HttpDispatcher`, `Kernel\ExecutionHandlerInterface` (`HttpExecutionHandler`), `SessionManager`, `CSRF`, `IdentityService`, `AssetsManager`, `ThemeRenderer`, `AdminDashboardRegistry`, `ClientDashboardRegistry`, `WebAuthnManager`, … and, at boot, applies the request's language and registers the core routes and the REST provider on `HttpDispatcher`. A host reuses it (through `BootManager`, as `ApplicationEnvironment` does) or binds the same services; either way the host's front controller ends in `HttpDispatcher`, for example through `Kernel\HTTPKernel` (`boot()`, `run()`, `terminate()`).

## What `boot()` must do

Compare `ApplicationEnvironment::boot()`:

1. Hand the data stores to the models: `DataStore::set_database()`, `DataStore::set_cache()`, `DataStore::set_urlmanager()`.
2. Give the models their keys: `DownloadToken::set_keys()` and `ServiceAccount::set_keys()` with the runtime secret and salt.
3. Resolve `HostedAppsRegistry`, `MonetizationRegistry` and `AppStorage` once, so their static accessors work.
4. Run the bootstrappers (routes, assets, console commands, extensions).
5. Authenticate the request's identity (`IdentityService::authenticate()`).

## Testing a host

`tests/Environment/HostContractTest.php` builds a minimal in-memory host and asserts that every port above resolves to the right type, that the three required ports have no core default, and that host bindings win over the defaults. A new host adapter can copy it: replace the test host's bindings with the host's own implementations and keep the assertions.

## Related guides

- [Architecture](architecture.md)
- [Extensions](extensions.md)
- [Themes](themes.md)
