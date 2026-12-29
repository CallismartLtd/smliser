# Page slots

Extensions can contribute HTML at named locations in the admin dashboard, public pages, and client dashboard. Each location is a **slot**: the template declares it with `$this->slot( $name, $context )` and an extension registers a `SlotContentInterface` for that name on `SlotManager`. An unregistered slot prints nothing. See [Page slots in extensions](developers/extensions.md#page-slots) for the registration API, priority, and safety rules.

## Naming pattern

A slot name is the template's path in dot notation followed by the position name:

```
<template dot path>.<position>
```

- **Admin templates** (`templates/admin/**.php`) use the path from `templates/` without `.php`, e.g. `templates/admin/contents/license/index.php` → `admin.contents.license.index.before-content`.
- **Theme templates** (`themes/default/templates/**.php`) use the path from `themes/default/templates/` without `.php`, e.g. `themes/default/templates/pages/home.php` → `pages.home.before-content`. The same names apply to templates in a child theme, because a theme overrides files by path.

Hyphens and digits in filenames stay as they are: `admin.contents.accounts.access-control-form.before-content`, `pages.errors.404.before-content`, `pages.repository.downloads.after-content`.

Every ordinary template has two positions:

| Position | Where it prints |
|---|---|
| `before-content` | At the start of the template, before its HTML. |
| `after-content` | At the end of the template, after its HTML. |

Special templates use positional names instead or as well:

| Template | Positions |
|---|---|
| `templates/admin/index.php` (admin shell) | `admin.index.before-content` before the shell renders; `admin.index.after-content` after the footer. |
| `templates/admin/header.php` | `admin.header.before-top-menu` before the top menu; `admin.header.after-top-menu` after it. |
| `templates/admin/menu.php` | `admin.menu.before-content` and `admin.menu.after-content` inside the menu navigation. |
| `templates/admin/content.php` | `admin.content.before-content` before the page output; `admin.content.after-content` after it. |
| `templates/admin/footer.php` | `admin.footer.before-scripts` before the footer scripts; `admin.footer.after-scripts` after them. |
| `themes/default/templates/layout.php` | `layout.before-header`, `layout.after-header`, `layout.before-content`, `layout.after-content`, `layout.before-footer`, `layout.after-footer`. |
| `themes/default/templates/frames/client-dashboard.php` | `frames.client-dashboard.after-menu`, `frames.client-dashboard.after-topbar`, `frames.client-dashboard.before-content`, `frames.client-dashboard.after-content`. |
| `themes/default/templates/partials/header.php` | `partials.header.before-content` and `partials.header.after-content` inside the site header. |
| `themes/default/templates/partials/footer.php` | `partials.footer.before-content` and `partials.footer.after-content` inside the site footer. |

## Context

The second argument to `$this->slot()` is an array passed to the content's `render( array $context )`.

- **Admin templates** receive `$data`: the array given to `TemplateLocator::render()` or `render_file()` (the same values available as template variables). Two included admin partials add their own values:
  - `admin.contents.modules.card.*`: `card` (the module card array) plus `$data`.
  - `admin.contents.modules.upload.*`: `$data` plus `upload_title`, `upload_lead`, `form_fields` (empty defaults when the including template does not set them).
- **Theme templates** receive `view` (the `View` object, also available as `$this->view()`) plus the View's data (`$this->view()->get_data()`). That is the page's data for pages, frames, and the layout. Partials also include the variables they render; those extra keys are listed in the tables below.
- Included admin partials (`modules/card.php`, `modules/upload.php`, `repository/uploader.php`) use the including template's `$data` for their `$data` context; `modules/card.php` and `modules/upload.php` add the keys noted above.

Never pass secrets, credentials, or another user's private data in a slot context. Slots are rendered for the current viewer only, but content added by an extension is trusted PHP and extensions may log or forward context values.

## Admin slots

| Slot | Template | Context |
|---|---|---|
| `admin.content.after-content` | `admin/content.php` | `$data` |
| `admin.content.before-content` | `admin/content.php` | `$data` |
| `admin.contents.accounts.access-control-form.after-content` | `admin/contents/accounts/access-control-form.php` | `$data` |
| `admin.contents.accounts.access-control-form.before-content` | `admin/contents/accounts/access-control-form.php` | `$data` |
| `admin.contents.accounts.index.after-content` | `admin/contents/accounts/index.php` | `$data` |
| `admin.contents.accounts.index.before-content` | `admin/contents/accounts/index.php` | `$data` |
| `admin.contents.accounts.principals.after-content` | `admin/contents/accounts/principals.php` | `$data` |
| `admin.contents.accounts.principals.before-content` | `admin/contents/accounts/principals.php` | `$data` |
| `admin.contents.broadcasts.compose.after-content` | `admin/contents/broadcasts/compose.php` | `$data` |
| `admin.contents.broadcasts.compose.before-content` | `admin/contents/broadcasts/compose.php` | `$data` |
| `admin.contents.broadcasts.index.after-content` | `admin/contents/broadcasts/index.php` | `$data` |
| `admin.contents.broadcasts.index.before-content` | `admin/contents/broadcasts/index.php` | `$data` |
| `admin.contents.broadcasts.search.after-content` | `admin/contents/broadcasts/search.php` | `$data` |
| `admin.contents.broadcasts.search.before-content` | `admin/contents/broadcasts/search.php` | `$data` |
| `admin.contents.index.after-content` | `admin/contents/index.php` | `$data` |
| `admin.contents.index.before-content` | `admin/contents/index.php` | `$data` |
| `admin.contents.license.form.after-content` | `admin/contents/license/form.php` | `$data` |
| `admin.contents.license.form.before-content` | `admin/contents/license/form.php` | `$data` |
| `admin.contents.license.index.after-content` | `admin/contents/license/index.php` | `$data` |
| `admin.contents.license.index.before-content` | `admin/contents/license/index.php` | `$data` |
| `admin.contents.license.logs.after-content` | `admin/contents/license/logs.php` | `$data` |
| `admin.contents.license.logs.before-content` | `admin/contents/license/logs.php` | `$data` |
| `admin.contents.license.purchase.after-content` | `admin/contents/license/purchase.php` | `$data` |
| `admin.contents.license.purchase.before-content` | `admin/contents/license/purchase.php` | `$data` |
| `admin.contents.license.purchases.after-content` | `admin/contents/license/purchases.php` | `$data` |
| `admin.contents.license.purchases.before-content` | `admin/contents/license/purchases.php` | `$data` |
| `admin.contents.license.view.after-content` | `admin/contents/license/view.php` | `$data` |
| `admin.contents.license.view.before-content` | `admin/contents/license/view.php` | `$data` |
| `admin.contents.modules.card.after-content` | `admin/contents/modules/card.php` | `$data` + `card` |
| `admin.contents.modules.card.before-content` | `admin/contents/modules/card.php` | `$data` + `card` |
| `admin.contents.modules.extensions.after-content` | `admin/contents/modules/extensions.php` | `$data` |
| `admin.contents.modules.extensions.before-content` | `admin/contents/modules/extensions.php` | `$data` |
| `admin.contents.modules.marketplace.after-content` | `admin/contents/modules/marketplace.php` | `$data` |
| `admin.contents.modules.marketplace.before-content` | `admin/contents/modules/marketplace.php` | `$data` |
| `admin.contents.modules.themes.after-content` | `admin/contents/modules/themes.php` | `$data` |
| `admin.contents.modules.themes.before-content` | `admin/contents/modules/themes.php` | `$data` |
| `admin.contents.modules.upload.after-content` | `admin/contents/modules/upload.php` | `$data` + `upload_title`, `upload_lead`, `form_fields` |
| `admin.contents.modules.upload.before-content` | `admin/contents/modules/upload.php` | `$data` + `upload_title`, `upload_lead`, `form_fields` |
| `admin.contents.options.cache.form.after-content` | `admin/contents/options/cache/form.php` | `$data` |
| `admin.contents.options.cache.form.before-content` | `admin/contents/options/cache/form.php` | `$data` |
| `admin.contents.options.cache.index.after-content` | `admin/contents/options/cache/index.php` | `$data` |
| `admin.contents.options.cache.index.before-content` | `admin/contents/options/cache/index.php` | `$data` |
| `admin.contents.options.cache.stats.after-content` | `admin/contents/options/cache/stats.php` | `$data` |
| `admin.contents.options.cache.stats.before-content` | `admin/contents/options/cache/stats.php` | `$data` |
| `admin.contents.options.datetime-format-field.after-content` | `admin/contents/options/datetime-format-field.php` | `$data` |
| `admin.contents.options.datetime-format-field.before-content` | `admin/contents/options/datetime-format-field.php` | `$data` |
| `admin.contents.options.email.editor.after-content` | `admin/contents/options/email/editor.php` | `$data` |
| `admin.contents.options.email.editor.before-content` | `admin/contents/options/email/editor.php` | `$data` |
| `admin.contents.options.email.form.after-content` | `admin/contents/options/email/form.php` | `$data` |
| `admin.contents.options.email.form.before-content` | `admin/contents/options/email/form.php` | `$data` |
| `admin.contents.options.email.index.after-content` | `admin/contents/options/email/index.php` | `$data` |
| `admin.contents.options.email.index.before-content` | `admin/contents/options/email/index.php` | `$data` |
| `admin.contents.options.email.templates.after-content` | `admin/contents/options/email/templates.php` | `$data` |
| `admin.contents.options.email.templates.before-content` | `admin/contents/options/email/templates.php` | `$data` |
| `admin.contents.options.index.after-content` | `admin/contents/options/index.php` | `$data` |
| `admin.contents.options.index.before-content` | `admin/contents/options/index.php` | `$data` |
| `admin.contents.options.monetization.form.after-content` | `admin/contents/options/monetization/form.php` | `$data` |
| `admin.contents.options.monetization.form.before-content` | `admin/contents/options/monetization/form.php` | `$data` |
| `admin.contents.options.monetization.monetization-providers.after-content` | `admin/contents/options/monetization/monetization-providers.php` | `$data` |
| `admin.contents.options.monetization.monetization-providers.before-content` | `admin/contents/options/monetization/monetization-providers.php` | `$data` |
| `admin.contents.options.routing.after-content` | `admin/contents/options/routing.php` | `$data` |
| `admin.contents.options.routing.before-content` | `admin/contents/options/routing.php` | `$data` |
| `admin.contents.options.site-image-field.after-content` | `admin/contents/options/site-image-field.php` | `$data` |
| `admin.contents.options.site-image-field.before-content` | `admin/contents/options/site-image-field.php` | `$data` |
| `admin.contents.options.theme.after-content` | `admin/contents/options/theme.php` | `$data` |
| `admin.contents.options.theme.before-content` | `admin/contents/options/theme.php` | `$data` |
| `admin.contents.repository.browser.after-content` | `admin/contents/repository/browser.php` | `$data` |
| `admin.contents.repository.browser.before-content` | `admin/contents/repository/browser.php` | `$data` |
| `admin.contents.repository.edit-artifacts.after-content` | `admin/contents/repository/edit-artifacts.php` | `$data` |
| `admin.contents.repository.edit-artifacts.before-content` | `admin/contents/repository/edit-artifacts.php` | `$data` |
| `admin.contents.repository.edit-generic.after-content` | `admin/contents/repository/edit-generic.php` | `$data` |
| `admin.contents.repository.edit-generic.before-content` | `admin/contents/repository/edit-generic.php` | `$data` |
| `admin.contents.repository.edit-software.after-content` | `admin/contents/repository/edit-software.php` | `$data` |
| `admin.contents.repository.edit-software.before-content` | `admin/contents/repository/edit-software.php` | `$data` |
| `admin.contents.repository.edit-wpplugin.after-content` | `admin/contents/repository/edit-wpplugin.php` | `$data` |
| `admin.contents.repository.edit-wpplugin.before-content` | `admin/contents/repository/edit-wpplugin.php` | `$data` |
| `admin.contents.repository.edit-wptheme.after-content` | `admin/contents/repository/edit-wptheme.php` | `$data` |
| `admin.contents.repository.edit-wptheme.before-content` | `admin/contents/repository/edit-wptheme.php` | `$data` |
| `admin.contents.repository.index.after-content` | `admin/contents/repository/index.php` | `$data` |
| `admin.contents.repository.index.before-content` | `admin/contents/repository/index.php` | `$data` |
| `admin.contents.repository.monetization.after-content` | `admin/contents/repository/monetization.php` | `$data` |
| `admin.contents.repository.monetization.before-content` | `admin/contents/repository/monetization.php` | `$data` |
| `admin.contents.repository.upload.after-content` | `admin/contents/repository/upload.php` | `$data` |
| `admin.contents.repository.upload.before-content` | `admin/contents/repository/upload.php` | `$data` |
| `admin.contents.repository.uploader.after-content` | `admin/contents/repository/uploader.php` | `$data` |
| `admin.contents.repository.uploader.before-content` | `admin/contents/repository/uploader.php` | `$data` |
| `admin.contents.repository.view.after-content` | `admin/contents/repository/view.php` | `$data` |
| `admin.contents.repository.view.before-content` | `admin/contents/repository/view.php` | `$data` |
| `admin.contents.reviews.index.after-content` | `admin/contents/reviews/index.php` | `$data` |
| `admin.contents.reviews.index.before-content` | `admin/contents/reviews/index.php` | `$data` |
| `admin.contents.system.background.after-content` | `admin/contents/system/background.php` | `$data` |
| `admin.contents.system.background.before-content` | `admin/contents/system/background.php` | `$data` |
| `admin.contents.system.diagnostics.after-content` | `admin/contents/system/diagnostics.php` | `$data` |
| `admin.contents.system.diagnostics.before-content` | `admin/contents/system/diagnostics.php` | `$data` |
| `admin.contents.system.health.after-content` | `admin/contents/system/health.php` | `$data` |
| `admin.contents.system.health.before-content` | `admin/contents/system/health.php` | `$data` |
| `admin.contents.system.index.after-content` | `admin/contents/system/index.php` | `$data` |
| `admin.contents.system.index.before-content` | `admin/contents/system/index.php` | `$data` |
| `admin.contents.system.maintenance.after-content` | `admin/contents/system/maintenance.php` | `$data` |
| `admin.contents.system.maintenance.before-content` | `admin/contents/system/maintenance.php` | `$data` |
| `admin.contents.system.queues.after-content` | `admin/contents/system/queues.php` | `$data` |
| `admin.contents.system.queues.before-content` | `admin/contents/system/queues.php` | `$data` |
| `admin.contents.system.signing-key.after-content` | `admin/contents/system/signing-key.php` | `$data` |
| `admin.contents.system.signing-key.before-content` | `admin/contents/system/signing-key.php` | `$data` |
| `admin.contents.system.updates.after-content` | `admin/contents/system/updates.php` | `$data` |
| `admin.contents.system.updates.before-content` | `admin/contents/system/updates.php` | `$data` |
| `admin.footer.after-scripts` | `admin/footer.php` | `$data` |
| `admin.footer.before-scripts` | `admin/footer.php` | `$data` |
| `admin.header.after-top-menu` | `admin/header.php` | `$data` |
| `admin.header.before-top-menu` | `admin/header.php` | `$data` |
| `admin.index.after-content` | `admin/index.php` | `$data` |
| `admin.index.before-content` | `admin/index.php` | `$data` |
| `admin.menu.after-content` | `admin/menu.php` | `$data` |
| `admin.menu.before-content` | `admin/menu.php` | `$data` |

## Public pages, client dashboard, and theme partials

| Slot | Template | Context |
|---|---|---|
| `frames.client-dashboard.after-content` | `frames/client-dashboard.php` | `view`, View data |
| `frames.client-dashboard.after-menu` | `frames/client-dashboard.php` | `view`, View data |
| `frames.client-dashboard.after-topbar` | `frames/client-dashboard.php` | `view`, View data |
| `frames.client-dashboard.before-content` | `frames/client-dashboard.php` | `view`, View data |
| `layout.after-content` | `layout.php` | `view`, View data |
| `layout.after-footer` | `layout.php` | `view`, View data |
| `layout.after-header` | `layout.php` | `view`, View data |
| `layout.before-content` | `layout.php` | `view`, View data |
| `layout.before-footer` | `layout.php` | `view`, View data |
| `layout.before-header` | `layout.php` | `view`, View data |
| `pages.auth.forgot-password.after-content` | `pages/auth/forgot-password.php` | `view`, View data |
| `pages.auth.forgot-password.before-content` | `pages/auth/forgot-password.php` | `view`, View data |
| `pages.auth.mfa.after-content` | `pages/auth/mfa.php` | `view`, View data |
| `pages.auth.mfa.before-content` | `pages/auth/mfa.php` | `view`, View data |
| `pages.auth.reset-password.after-content` | `pages/auth/reset-password.php` | `view`, View data |
| `pages.auth.reset-password.before-content` | `pages/auth/reset-password.php` | `view`, View data |
| `pages.auth.sign-in.after-content` | `pages/auth/sign-in.php` | `view`, View data |
| `pages.auth.sign-in.before-content` | `pages/auth/sign-in.php` | `view`, View data |
| `pages.auth.sign-up.after-content` | `pages/auth/sign-up.php` | `view`, View data |
| `pages.auth.sign-up.before-content` | `pages/auth/sign-up.php` | `view`, View data |
| `pages.auth.signed-out.after-content` | `pages/auth/signed-out.php` | `view`, View data |
| `pages.auth.signed-out.before-content` | `pages/auth/signed-out.php` | `view`, View data |
| `pages.auth.verify-email.after-content` | `pages/auth/verify-email.php` | `view`, View data |
| `pages.auth.verify-email.before-content` | `pages/auth/verify-email.php` | `view`, View data |
| `pages.checkout.after-content` | `pages/checkout.php` | `view`, View data |
| `pages.checkout.before-content` | `pages/checkout.php` | `view`, View data |
| `pages.client.account.after-content` | `pages/client/account.php` | `view`, View data |
| `pages.client.account.before-content` | `pages/client/account.php` | `view`, View data |
| `pages.client.app-license.after-content` | `pages/client/app-license.php` | `view`, View data |
| `pages.client.app-license.before-content` | `pages/client/app-license.php` | `view`, View data |
| `pages.client.app-licenses.after-content` | `pages/client/app-licenses.php` | `view`, View data |
| `pages.client.app-licenses.before-content` | `pages/client/app-licenses.php` | `view`, View data |
| `pages.client.app-monetization-list.after-content` | `pages/client/app-monetization-list.php` | `view`, View data |
| `pages.client.app-monetization-list.before-content` | `pages/client/app-monetization-list.php` | `view`, View data |
| `pages.client.app-monetization.after-content` | `pages/client/app-monetization.php` | `view`, View data |
| `pages.client.app-monetization.before-content` | `pages/client/app-monetization.php` | `view`, View data |
| `pages.client.app-new.after-content` | `pages/client/app-new.php` | `view`, View data |
| `pages.client.app-new.before-content` | `pages/client/app-new.php` | `view`, View data |
| `pages.client.app-sales.after-content` | `pages/client/app-sales.php` | `view`, View data |
| `pages.client.app-sales.before-content` | `pages/client/app-sales.php` | `view`, View data |
| `pages.client.app.after-content` | `pages/client/app.php` | `view`, View data |
| `pages.client.app.before-content` | `pages/client/app.php` | `view`, View data |
| `pages.client.apps.after-content` | `pages/client/apps.php` | `view`, View data |
| `pages.client.apps.before-content` | `pages/client/apps.php` | `view`, View data |
| `pages.client.license.after-content` | `pages/client/license.php` | `view`, View data |
| `pages.client.license.before-content` | `pages/client/license.php` | `view`, View data |
| `pages.client.licenses.after-content` | `pages/client/licenses.php` | `view`, View data |
| `pages.client.licenses.before-content` | `pages/client/licenses.php` | `view`, View data |
| `pages.client.not-found.after-content` | `pages/client/not-found.php` | `view`, View data |
| `pages.client.not-found.before-content` | `pages/client/not-found.php` | `view`, View data |
| `pages.client.organization.after-content` | `pages/client/organization.php` | `view`, View data |
| `pages.client.organization.before-content` | `pages/client/organization.php` | `view`, View data |
| `pages.client.organizations.after-content` | `pages/client/organizations.php` | `view`, View data |
| `pages.client.organizations.before-content` | `pages/client/organizations.php` | `view`, View data |
| `pages.client.overview.after-content` | `pages/client/overview.php` | `view`, View data |
| `pages.client.overview.before-content` | `pages/client/overview.php` | `view`, View data |
| `pages.client.purchases.after-content` | `pages/client/purchases.php` | `view`, View data |
| `pages.client.purchases.before-content` | `pages/client/purchases.php` | `view`, View data |
| `pages.client.security.after-content` | `pages/client/security.php` | `view`, View data |
| `pages.client.security.before-content` | `pages/client/security.php` | `view`, View data |
| `pages.client.settings.after-content` | `pages/client/settings.php` | `view`, View data |
| `pages.client.settings.before-content` | `pages/client/settings.php` | `view`, View data |
| `pages.client.transfers.after-content` | `pages/client/transfers.php` | `view`, View data |
| `pages.client.transfers.before-content` | `pages/client/transfers.php` | `view`, View data |
| `pages.documentation.after-content` | `pages/documentation.php` | `view`, View data |
| `pages.documentation.before-content` | `pages/documentation.php` | `view`, View data |
| `pages.errors.404.after-content` | `pages/errors/404.php` | `view`, View data |
| `pages.errors.404.before-content` | `pages/errors/404.php` | `view`, View data |
| `pages.errors.405.after-content` | `pages/errors/405.php` | `view`, View data |
| `pages.errors.405.before-content` | `pages/errors/405.php` | `view`, View data |
| `pages.home.after-content` | `pages/home.php` | `view`, View data |
| `pages.home.before-content` | `pages/home.php` | `view`, View data |
| `pages.repository.app.after-content` | `pages/repository/app.php` | `view`, View data |
| `pages.repository.app.before-content` | `pages/repository/app.php` | `view`, View data |
| `pages.repository.downloads.after-content` | `pages/repository/downloads.php` | `view`, View data |
| `pages.repository.downloads.before-content` | `pages/repository/downloads.php` | `view`, View data |
| `pages.repository.index.after-content` | `pages/repository/index.php` | `view`, View data |
| `pages.repository.index.before-content` | `pages/repository/index.php` | `view`, View data |
| `pages.repository.type.after-content` | `pages/repository/type.php` | `view`, View data |
| `pages.repository.type.before-content` | `pages/repository/type.php` | `view`, View data |
| `pages.signing-key.after-content` | `pages/signing-key.php` | `view`, View data |
| `pages.signing-key.before-content` | `pages/signing-key.php` | `view`, View data |
| `partials.auth.signed-in.after-content` | `partials/auth/signed-in.php` | `view`, View data |
| `partials.auth.signed-in.before-content` | `partials/auth/signed-in.php` | `view`, View data |
| `partials.dashboard.top-menu-item.after-content` | `partials/dashboard/top-menu-item.php` | `view`, View data + `item` |
| `partials.dashboard.top-menu-item.before-content` | `partials/dashboard/top-menu-item.php` | `view`, View data + `item` |
| `partials.diagrams.connected.after-content` | `partials/diagrams/connected.php` | `view`, View data |
| `partials.diagrams.connected.before-content` | `partials/diagrams/connected.php` | `view`, View data |
| `partials.diagrams.missing.after-content` | `partials/diagrams/missing.php` | `view`, View data |
| `partials.diagrams.missing.before-content` | `partials/diagrams/missing.php` | `view`, View data |
| `partials.diagrams.no-session.after-content` | `partials/diagrams/no-session.php` | `view`, View data |
| `partials.diagrams.no-session.before-content` | `partials/diagrams/no-session.php` | `view`, View data |
| `partials.diagrams.session-closed.after-content` | `partials/diagrams/session-closed.php` | `view`, View data |
| `partials.diagrams.session-closed.before-content` | `partials/diagrams/session-closed.php` | `view`, View data |
| `partials.footer.after-content` | `partials/footer.php` | `view`, View data |
| `partials.footer.before-content` | `partials/footer.php` | `view`, View data |
| `partials.header.after-content` | `partials/header.php` | `view`, View data + `principal`, `current`, `links` |
| `partials.header.before-content` | `partials/header.php` | `view`, View data + `principal`, `current`, `links` |
| `partials.repository.cards.after-content` | `partials/repository/cards.php` | `view`, View data + `apps`, `empty` |
| `partials.repository.cards.before-content` | `partials/repository/cards.php` | `view`, View data + `apps`, `empty` |
| `partials.repository.details-wpplugin.after-content` | `partials/repository/details-wpplugin.php` | `view`, View data + `app` |
| `partials.repository.details-wpplugin.before-content` | `partials/repository/details-wpplugin.php` | `view`, View data + `app` |
| `partials.repository.details-wptheme.after-content` | `partials/repository/details-wptheme.php` | `view`, View data + `app` |
| `partials.repository.details-wptheme.before-content` | `partials/repository/details-wptheme.php` | `view`, View data + `app` |
| `partials.repository.pagination.after-content` | `partials/repository/pagination.php` | `view`, View data + `pagination` |
| `partials.repository.pagination.before-content` | `partials/repository/pagination.php` | `view`, View data + `pagination` |
| `partials.repository.pricing.after-content` | `partials/repository/pricing.php` | `view`, View data + `tiers` |
| `partials.repository.pricing.before-content` | `partials/repository/pricing.php` | `view`, View data + `tiers` |
| `partials.repository.toolbar.after-content` | `partials/repository/toolbar.php` | `view`, View data + `types`, `search`, `current` |
| `partials.repository.toolbar.before-content` | `partials/repository/toolbar.php` | `view`, View data + `types`, `search`, `current` |
| `partials.route.after-content` | `partials/route.php` | `view`, View data + `route` |
| `partials.route.before-content` | `partials/route.php` | `view`, View data + `route` |
| `partials.status.after-content` | `partials/status.php` | `view`, View data + `diagram`, `heading`, `message`, `tone`, `actions`, `detail` |
| `partials.status.before-content` | `partials/status.php` | `view`, View data + `diagram`, `heading`, `message`, `tone`, `actions`, `detail` |

## Related guides

- [Extensions](developers/extensions.md)
- [Themes](developers/themes.md)
