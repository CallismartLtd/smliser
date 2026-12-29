# Reference — Glossary

Terms used throughout the Smart License Server documentation.

| Term | Meaning |
|---|---|
| **Activation** | A record that a license is active on a particular site (domain). |
| **Activation limit** | The maximum number of sites a license can be active on at once. |
| **Admin dashboard** | The system administrator's interface: settings, users, repository, licenses, tools. |
| **API key** | A secret used to authenticate REST API requests (for service accounts and CLI). |
| **App owner** | A user or organization that owns one or more hosted applications. |
| **App type** | The kind of hosted application: `software`, `wpplugin`, `wptheme`, or a registered custom type. |
| **Artifact** | A downloadable file released alongside an application's main package (checksums, release notes). |
| **Asset** | An image describing an application: icon, cover, banner, or screenshot. |
| **Capability** | A single permission, such as `hosted_apps.update` or `monetization.license.issue`. |
| **Cache adapter** | A storage backend for the cache: runtime, binary file, APCu, Memcached, Redis, SQLite. |
| **Client dashboard** | The customer-facing portal: licenses, purchases, apps, account, security. |
| **Environment** | The pluggable host abstraction; standalone installations use `ApplicationEnvironment`. |
| **Extension** | Code that adds features without changing core: routes, providers, app types, dashboard pages. |
| **Hosted app** | An application published on the server: a custom app, WordPress plugin, or WordPress theme. |
| **License** | What a buyer receives: a license key, service ID, activations, expiry, and features. |
| **License key** | The secret a customer's site sends to activate the license. |
| **License holder** | A customer who has been issued a license. |
| **Monetization** | An application's selling switch and its pricing tiers. |
| **On-site provider** | A payment provider whose checkout runs on this server's checkout page (manual payment built in; extensions add more). |
| **Pricing tier** | One thing an application sells: the license template and its pricing. |
| **Provider** | Who takes payment and proves a sale happened. |
| **Release** | A published version of an application: a main package plus optional artifacts. |
| **Remote provider** | A payment provider whose checkout runs elsewhere (remote store built in). |
| **Repository** | The public catalog of hosted applications. |
| **REST API** | The versioned API (`/smliser/v1`) for licenses, apps, releases, downloads, and webhooks. |
| **Role** | A named collection of capabilities. Platform roles (`system_admin`, etc.) open the admin dashboard; organization roles govern one organization. |
| **Service account** | An account that acts for a person or organization; remote stores authenticate with its key. |
| **Service ID** | The ID a customer's site activates a license with, together with the license key. |
| **Setup token** | A one-time token proving server access; used by the installer to claim ownership. |
| **Site theme** | A theme that restyles this server's public pages (not the admin dashboard). |
| **Slug** | A URL-friendly identifier derived from a name. |
| **System administrator** | The person who installs and operates the server. |
| **Theme** | A site theme (public pages) or a hosted WordPress theme (an app type). Distinct concepts. |
| **Webhook** | An HTTP callback from a payment platform notifying the server of a payment event. |
