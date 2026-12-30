# General settings

**Settings → General** covers how the repository is named and presented, how dates are shown, where notifications go, license defaults, and limits.

![Admin dashboard: the settings page with general options](../assets/screenshots/admin-13-settings.png)

Settings are grouped into sections. Each field below shows its label, what it means, and its default.

## Site

| Field | Meaning | Default |
|---|---|---|
| **Repository Name** | Public name of this license repository. Appears in system emails, API responses, and administrative interfaces. | `Smart License Server` |
| **Site Language** | Language of the admin and client dashboards, emails, and public pages. Users can still choose their own language in preferences. "Automatic" follows each visitor's browser language when a translation is installed. | Automatic (browser language) |
| **Environment Mode** | Whether this repository operates in production, staging, or development mode. | `production` |

## Date and time

Dates are stored in UTC and shown in this timezone and format across the dashboards, emails, and the command line.

| Field | Meaning | Default |
|---|---|---|
| **Timezone** | The timezone dates and times are shown in. | Server's display timezone |
| **Date format** | How dates are written. Pick a preset or write your own with PHP `date()` characters. | Locale date format |
| **Time format** | How times are written. Pick a preset or write your own with PHP `date()` characters. | Locale time format |

## Contact emails

| Field | Meaning | Default |
|---|---|---|
| **Administration Email** | Primary email address for receiving system notifications, error reports, and administrative alerts. | (empty) |
| **Hosting Email** | Designated contact email for server, infrastructure, or application hosting-related issues and notifications. | (empty) |
| **Support Email** | Customer-facing support email address used in license communications and support responses. | (empty) |

## License defaults

Used when a license is created without its own values.

| Field | Meaning | Default |
|---|---|---|
| **License Key Prefix** | Prefix automatically added to generated license keys (for example `SMLISER-XXXX-XXXX`). Helps identify the issuing system. | `SMLISER` |
| **Default License Duration (Days)** | Default number of days a newly generated license remains valid when no expiration date is specified. | `365` |
| **Default License Activation Limit** | Default number of activations allowed per license key. | `1` |

## API and retention

| Field | Meaning | Default |
|---|---|---|
| **API Rate Limit (Per Minute)** | Maximum number of API requests allowed per client within a one-minute window. | `60` |
| **Log Retention (Days)** | Number of days system logs are retained before automatic cleanup. | `30` |
| **Receipt Retention (Days)** | Days a payment receipt is kept after its purchase request is approved or rejected. The receipt file is then deleted; the request stays as a record. `0` keeps receipts forever. | `90` |

## Reviews and ratings

| Field | Meaning | Default |
|---|---|---|
| **Allow Guest Reviews** | Let visitors without an account rate and review apps. Guests give their name and email address; only a keyed hash of the address is stored, and each address can review an app once. | Off |
| **Moderate Reviews** | Hold new and changed reviews until an administrator approves them. Only approved reviews are shown publicly and counted in an app's rating. | Off |

## Accounts and checkout

| Field | Meaning | Default |
|---|---|---|
| **Disable Account Registration** | Prevent visitors from creating new accounts. The sign-up page redirects to sign-in and no new accounts can be created. | Off |
| **Disable Guest Checkout** | Require buyers to sign in before purchasing a license. Guests without an account cannot start a checkout. | Off |

## Legal pages

| Field | Meaning | Default |
|---|---|---|
| **Terms URL** | Full URL to your Terms of Service or license agreement page. Linked from sign-up, checkout, and the public pages. | (empty) |
| **Privacy Policy URL** | Full URL to your privacy policy page. Linked from sign-up, checkout, and the public pages. | (empty) |

## Branding: favicon and logo

| Field | Meaning | Limits |
|---|---|---|
| **Site Favicon** | Icon shown in browser tabs and bookmarks for the admin dashboard, client dashboard, and public pages. Upload a square PNG or ICO file. | ≤ MAX KB, between MIN and MAX pixels per side |
| **Site Logo** | Image that stands for this site outside its own pages, such as in authenticator apps beside its sign-in codes. Without a logo, those apps choose their own picture. Upload a PNG or JPEG file. | ≤ MAX KB, between MIN and MAX pixels per side; square works best |

The exact size limits are shown on the settings page. Uploading an image does not apply it until you save.

## Saving

Click **Save changes** at the bottom of the page. The favicon and logo are saved through separate upload controls; a message confirms when an image is chosen and needs saving.

Checkboxes that are unchecked post nothing, so an unchecked box saves as off.

## Verifying the configuration

- Open the home page and confirm the repository name appears in the header.
- Check emails use the administration/support address you set.
- Create a test license and confirm its duration and activation limit match the defaults you set.
- Visit a public page in a different language and confirm the site language picker works.

## Related guides

- [Settings — email](email.md)
- [Settings — routes](routes.md)
- [Administration — dashboard](../administration/dashboard.md)
- [Reference — environment variables](../reference/environment-variables.md)
