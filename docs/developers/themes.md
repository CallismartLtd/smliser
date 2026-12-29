# Themes

A site theme decides how this installation's public pages look: the home page, the repository, sign-in, purchase pages, and the client dashboard. The admin dashboard is not themed.

Not to be confused with a hosted WordPress theme (the "theme" app type): a site theme styles this server's own pages.

- [How pages are rendered](#how-pages-are-rendered)
- [Layout](#layout)
- [Templates](#templates)
- [Inside a template](#inside-a-template)
- [Assets](#assets)
- [Forms and actions](#forms-and-actions)
- [Install and activate](#install-and-activate)
- [Rules](#rules)

## How pages are rendered

A page handler never prints. It returns a `View`: a template name, data, a status code, and a title. The active theme renders it:

```
request → route → handler → View('repository.app', [...data]) → theme → HTML response
```

Templates come from a **chain**: the active theme, its parent (if any), then the built-in `default` theme. Each template, partial, and asset is taken from the first theme in the chain that has it, so a theme ships only what it changes. A theme with just a stylesheet and a `layout.php` is complete.

If the active theme fails (a missing file, a template that throws), the error is logged and the page is rendered again with the default theme alone: a broken theme never leaves a blank page.

## Layout

```
acme/                     The folder name is the slug.
  theme.json              Manifest.
  templates/
    layout.php            The document: <html> to </html>.
    pages/<name>.php      One per page template.
    frames/<name>.php     Wrappers around a group of pages (the client dashboard).
    partials/<name>.php   Pieces included by other templates.
  assets/                 Published at /themes/<slug>/.
    screenshot.png        Optional preview image; .jpg, .webp and .svg are also supported.
```

`theme.json`:

```json
{
  "slug": "acme",
  "name": "Acme",
  "version": "1.0.0",
  "requires": "0.6.0",
  "parent": "default",
  "description": "Acme's brand on the public pages.",
  "author": "Acme"
}
```

`slug`, `name`, and `version` are required. `parent` names another installed theme to inherit from; a parent cannot have a parent itself (the default theme is always last in the chain anyway).

## Templates

Names are dot slugs: `repository.app` is `templates/pages/repository/app.php`, `errors.404` is `templates/pages/errors/404.php`. The default theme's templates are the reference: copy the one you want to change from `themes/default/templates/` and edit it.

| Template | Page |
|---|---|
| `layout.php` | Every page's document. Gets `$content` (the page's HTML) and `$view`. |
| `pages/home.php` | `/` |
| `pages/repository/index.php`, `type.php`, `app.php`, `downloads.php` | The repository: all apps, one type, one app, its downloads. |
| `pages/checkout.php` | Checkout: a tier's page (`view` `checkout`), a purchase's page (`purchase`) and "not available" (`unavailable`). See [Monetization → Checkout endpoints for themes](#checkout-endpoints-for-themes) for the endpoints its script calls. |
| `pages/documentation.php`, `pages/signing-key.php` | API documentation, the package signing key. |
| `pages/auth/*.php` | Sign in, sign up, two-step sign-in, password reset, email verification, signed out. |
| `frames/client-dashboard.php` | The client dashboard's chrome (menus) around its pages. |
| `pages/client/*.php` | Client dashboard pages: overview, licenses, purchases, apps, app licenses, monetization, app sales, organizations, account, security, settings. |
| `pages/errors/404.php`, `405.php` | Errors. |
| `partials/header.php`, `footer.php` | Site header and footer. |
| `partials/status.php` | A status message with a diagram and actions (used for empty and error states). |
| `partials/repository/*.php` | App cards, details, pricing, pagination, toolbar. |

Each page's variables are listed in the template's docblock (`@var`) and in the handler that builds its `View`. Keep every variable a template documents working when you override it: handlers can add data in a minor version, but do not remove it.

## Inside a template

`$this` is a `ThemeContext`:

| Method | |
|---|---|
| `$this->head()` | Prints the title, meta, favicon, styles, and head scripts. Call it in `<head>` of `layout.php`. |
| `$this->footer()` | Prints footer scripts. Call it before `</body>`. |
| `$this->partial( 'repository.cards', [ 'apps' => $apps ] )` | Includes `partials/repository/cards.php` from the chain. `has_partial()` checks first. |
| `$this->slot( 'pages.home.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() )` | Prints registered extension content at a declared slot; see [Page slots](../slots.md) and the [slot reference](../slots.md). |
| `$this->enqueue_style( 'style', 'css/acme.css' )`, `enqueue_script( 'script', 'js/acme.js', [ 'i18n' ] )` | Your theme's assets, by path under `assets/`. Call before `head()`. |
| `$this->asset_url( 'img/logo.svg' )` | URL of a theme asset (from the chain). |
| `$this->url( '/path' )`, `$this->urls()` | Site URLs; the URL manager (repository, client dashboard, login URLs). |
| `$this->principal()` | The signed-in principal, or `null`. |
| `$this->title()`, `$this->view()`, `$this->request()`, `$this->theme()` | The page title, the View, the request, the active theme. |

`$view->get( 'key' )` reads the View's data; `$view->get_frame()` says whether the page is inside a frame (the default layout skips the site header then). Built-in templates call `$this->slot()` for extension locations; keep those calls (with their names and context) when you override a template, or extensions adding content there stop appearing on your theme. The names and contexts are in the [slot reference](../slots.md).

### Strings and escaping, always

```php
<h1><?php smliser_esc_html_e( 'Licenses' ); ?></h1>
<a href="<?php echo escUrl( $app['url'] ); ?>"><?php echo escHtml( $app['name'] ); ?></a>
<input value="<?php echo escAttr( $value ); ?>">
```

Strings in the `smliser` text domain are translated by the core's catalogs. Strings a theme adds need its own translations. See [i18n](i18n.md).

## Assets

`assets/` is published to `public/themes/<slug>/` when the theme is installed (`smliser theme publish` publishes it again). Pages also add core assets themselves (`View::add_style()`, `add_script()`); `head()` and `footer()` print yours and theirs, once each.

The default theme's `css/theme.css` uses CSS custom properties (`--bg`, `--surface`, `--ink`, `--muted`, `--accent`, `--border`, …) with a dark variant; a child theme can restyle most of the site by overriding them.

### Theme card image

The installed theme card in **Admin → Modules → Themes** looks for a preview image in the theme's `assets/` directory, in this order:

```text
screenshot.png
screenshot.jpg
screenshot.webp
screenshot.svg
```

The first file found is shown and published at `/themes/<slug>/screenshot.<ext>`. If none is present, the card uses the theme name's initial.

## Forms and actions

Forms post to JSON actions through the core `page-forms.js`, with a markup contract any theme follows (documented in `assets/js/page-forms.js`):

| Markup | Effect |
|---|---|
| `form[data-smliser-form]` | Posted with `fetch()` (CSRF header included); the answer `{ success, message, redirect }` is shown, then followed. |
| `[data-smliser-form-message]` inside it | Where the message goes. |
| `form[data-confirm="Question?"]`, `data-confirm-label`, `data-confirm-danger` | Asks first. |
| `select[data-fieldset-switch]` + `fieldset[data-fieldset-for="<select name>"][data-fieldset-value="<value>"]` | Shows only the fieldsets of the selected value; the others are disabled, so not posted. |
| `fieldset[data-shown-by="<checkbox id>"]` | Shown, and posted, only while that checkbox is ticked. |
| `button[data-add-row="<name>"]` + `template#<name>` + `[data-rows="<name>"][data-next-index]` | Adds a row from the template; `__i__` in it becomes the next index. |
| `textarea[data-list-input="Placeholder"]` | Shows one-per-line values (features) as chips: Enter or a comma adds one. The textarea stays in the form, hidden, and posts one value per line (`SmliserListInput` in `assets/js/globals.js`). |
| `input[data-password-meter]` + `[data-password-strength]` | A password strength meter. |
| `input[type=file][data-smliser-uploader]` | The file uploader. |

Keep the field names and these attributes when you restyle a form: the action reads them.

## Install and activate

From **Admin → Modules → Themes**, or the console:

```sh
smliser theme install acme                         # from the marketplace
smliser theme install ./acme-1.0.0.zip --trust-unsigned --activate
smliser theme activate acme
smliser theme activate default                     # back to the built-in theme
smliser theme update --all
smliser theme remove acme
```

A package is a ZIP holding one folder named after the slug. Marketplace themes are hosted as apps of the type **Smliser Themes**, signed like extensions (see [Extensions → Publish on a marketplace](extensions.md#publish-on-a-marketplace)).

## Rules

- Templates print only. No database queries, no state changes: what a page needs comes from its View.
- Escape every value; translate every string.
- Keep the layout working at phone width; the default theme is responsive and supports right-to-left languages (`smliser_language_attributes()` on `<html>`).
- Do not add routes in a theme. Pages belong to the core and to extensions; a theme only renders them.

## Checkout endpoints (for themes)

The checkout page and the purchase page are rendered by the site theme's `pages/checkout.php` template; the default theme's `assets/js/checkout.js` drives them. A theme that replaces the template keeps the same endpoints. Every `POST` goes through the CSRF middleware: send the page's token in the `X-CSRF-Token` header or a `_token` field, from the same origin (the default theme's `smliserFetch()` sends the header).

| Route | Purpose |
|---|---|
| `GET /checkout/<tier ID>` | The tier's checkout page. 410 when the tier cannot be bought (no price, no ready provider, selling off, archived). `/purchase/<tier ID>` redirects here. |
| `GET /checkout/purchase/<checkout ID>` | The purchase page. 404 for anyone but its buyer. |
| `POST /checkout/<tier ID>/start` | Start a purchase. Body: `provider_id`, `currency`, and for guests `buyer_name`, `buyer_email`; `renew` (a license ID) to renew a license by hand. |
| `POST /checkout/<tier ID>/claim` | Claim a free tier (signed-in, verified email). |
| `POST /checkout/purchase/<checkout ID>/pay` | Start the payment again for a purchase that is still open. |
| `POST /checkout/purchase/<checkout ID>/verify` | Ask the provider about the payment. JSON body: `hint` (an object, what the widget got). |
| `POST /checkout/purchase/<checkout ID>/receipt` | Manual payment: multipart `receipt` (JPEG, PNG, WEBP or PDF, up to 5 MB), `payment_reference`, `note`. |
| `POST /checkout/purchase/<checkout ID>/cancel` | Cancel a purchase that was not paid. Never cancels or refunds a payment. |

`start` and `pay` answer:

```json
{
  "success": true,
  "purchase_url": "https://example.com/checkout/purchase/<checkout ID>/",
  "step": { "type": "redirect", "url": "https://pay.example/..." }
}
```

`step.type` is `redirect` (send the buyer to `step.url`), `widget` (`step.script_url`, `step.provider`, `step.config`, `step.verify_url`: load the script and call the handler it registers), or `review` (go to `purchase_url`, which shows the instructions and the receipt form).

`verify` answers `{ success, status, status_label, completed, message }`; `claim`, `receipt`, and `cancel` answer `{ success, message, redirect }`. Errors answer `{ success: false, message, field_id }` with the HTTP status of the problem (400 bad input, 401 sign-in needed, 403 not allowed, 404 not found, 409 conflict, 410 not for sale, 503 provider unavailable).
