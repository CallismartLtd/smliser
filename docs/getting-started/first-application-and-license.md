# First application and license

This page walks you through your first end-to-end workflow: register an application, publish a release, create a license, and activate it. It is the fastest way to confirm Smart License Server works.

You need to be signed in as the system administrator (or as an application owner with the appropriate capabilities).

## Step 1: Register your first application

An **application** is a piece of software you publish: a custom application, a WordPress plugin, a WordPress theme, or any registered app type. Each application has a type, a name, a slug, a version, and downloadable packages.

### In the client dashboard

1. Sign in and open the **Client Dashboard** (from the top menu or the home page).
2. Go to **Apps** and click **Upload an app**.
3. Choose an application type:
   - **Software** — any other software package (`.zip`).
   - **WordPress Plugin** — a plugin for WordPress sites.
   - **WordPress Theme** — a theme for WordPress sites.
   - Custom app types added through extensions may also appear here.
4. Upload the application package (a `.zip` file). For a new application the package is required.
5. Fill in the details:
   - **Name** (required) — the public name of the application.
   - **Author** (required) — the full name of the application author.
   - **Author profile URL**, **Homepage URL**, **Support URL**, **Documentation URL** (optional).
6. Click **Save**.

The application is created with status **active**. Its version is read from the package (WordPress plugins and themes extract it from `readme.txt` and `style.css`; custom applications should define it in `app.json`). You can change the version on upload with the `force` option if it is older than the current version.

> You can also register applications from the **Admin dashboard → Repository**, and manage versions, assets, and artifacts there. The client dashboard is for the application's owner.

![Client dashboard: an application's page with details, assets, and artifacts](../assets/screenshots/client-03-app-view.png)

### What you get

The application receives a **slug** (a URL-friendly identifier derived from its name) and a **public URL** on your repository, for example `https://your-domain/repository/software/my-demo-app`.

## Step 2: Publish your first release

A release is a published version of the application. It consists of a main package file (`.zip`) and optional artifacts (checksums, signatures, release notes).

### Uploading the package

The package is uploaded when you create the application (step 1) or later on the application's page:

1. Open the application's page (**Apps → your app**).
2. Go to **Artifacts** and upload the main package, for example `my-demo-app-1.0.0.zip`.
3. Optionally upload additional artifacts, such as a `.sha256` checksum file or documentation.

The main package is the file customers download when they activate a license.

### Pricing tiers and monetization

To sell the application, you need at least one **pricing tier**:

1. Open the application's page and go to **Monetization**.
2. Click **Add tier**.
3. Fill in:
   - **Name** — what buyers see, for example "Pro" or "Agency".
   - **Term** — how long a license lasts: days, months, years, or lifetime.
   - **Sites** — how many sites one license activates on (or unlimited).
   - **Features** — feature flags copied onto the license; your application reads them.
   - **Start date** (optional) — licenses issued before this date start on it instead of when issued (useful for launches and pre-sales).
   - **Pricing** — free, or paid with a price list (one price per currency, for example `USD 49.00`). A paid tier with no price is not for sale.
   - **Recurring** — for a paid tier with a term: bill automatically every term where the provider supports it.
4. Choose the providers that sell this tier:
   - **Manual payment** (built in) — the buyer pays outside the system (bank transfer) and uploads a receipt; an administrator confirms it.
   - **Remote store** (built in) — a store outside this server sells the tier and calls the REST Licensing API to issue the license.
5. Set the tier to **Active** so it is for sale.

A free tier has no price and needs no provider. The checkout page offers **Get it free**: the buyer signs in with a verified email address and the license is issued at once. Each account gets one license per free tier, so a free tier with a short term is a **trial** that cannot be claimed again.

![Admin dashboard: the application view with monetization and assets](../assets/screenshots/admin-05-app-view.png)

## Step 3: Create your first license

You can issue a license in two ways:

- **Through a sale** — a customer buys a tier at checkout and the license is issued automatically.
- **By hand** — an administrator or application owner issues a license directly from a dashboard.

### Issuing a license by hand (application owner)

1. Open the application's page in the client dashboard (**Apps → your app**).
2. Go to **App licenses** and click **Issue a license**.
3. Choose the pricing tier the license is based on.
4. Enter the **licensee email** — the license is delivered to this address. If a verified account owns that address, the license is linked to it from the start.
5. Optionally enter the licensee's name.
6. The **service ID** is generated when empty; it is the ID the customer's sites activate the license with, together with the license key.
7. Set the start date and end date, or leave them to follow the tier's term.
8. Set the activation limit (how many sites the license can activate on).
9. Click **Issue**.

The license key is **generated, never typed**. You can copy it and send it to the customer.

### Issuing a license by hand (system administrator)

1. Open the **Admin dashboard → Licenses**.
2. Click **Add new**.
3. Choose the application and pricing tier.
4. Enter the licensee email and name.
5. Set the duration, expiry, and activation limit.
6. Click **Issue**.

License statuses: `active`, `expired`, `lifetime`, `inactive`, `pending`, `suspended`, `revoked`, `deactivated`.

## Step 4: Activate and test the license

The customer (license holder) activates the license on their site:

1. The customer signs in to the client dashboard.
2. Goes to **My licenses**.
3. Sees the license, with its key and service ID (each with a copy button).
4. Activates it on a site (domain). The activation counts against the license's activation limit.
5. Views the license's activation history.

The customer can **deactivate** a license (freeing all its activations) from the client dashboard, but cannot free a single site or reactivate it themselves — those are application-owner actions. Through the **public REST API**, however, anyone with the license key and service ID may uninstall (free) a single licensed site: `POST /smliser/v1/license-uninstallation`.

> On the public REST API, anyone with the license key and service ID may activate, validate, deactivate, and uninstall (free) a licensed site. See [Developers › REST API › Licensing](../developers/api/licensing.md).

## Step 5: Verify the system works

Check each piece:

- The application appears in the repository (public catalog) and in the client dashboard.
- The release package can be downloaded through the application's page.
- The checkout page for a paid tier shows the price and the ways to pay.
- A free tier can be claimed by a signed-in user with a verified email.
- The license appears in **My licenses** for the licensee.
- Activation creates a site record; deactivation removes it.
- Emails (license delivery, purchase confirmation) are sent if you configured an email provider.

If anything does not work, see [Reference › Troubleshooting](../reference/troubleshooting.md).

## What comes next

- Configure [email](../settings/email.md) and [background processing](../administration/background-processing.md) so license delivery and expiry reminders run.
- Read the [Application Owner guide](../application-owners/index.md) for releases, licenses, and analytics.
- Read the [License Holder guide](../license-holders/index.md) for the customer experience.
- Read the [Developer guide](../developers/index.md) for the REST API, extensions, and themes.
