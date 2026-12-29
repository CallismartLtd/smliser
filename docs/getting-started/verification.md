# Verification

After installation, first-time setup, and your first application and license, confirm the whole system works. Use this checklist before you go live.

## Installation checklist

| Item | How to check |
|---|---|
| Application loads | Open your site URL; the home page and repository load without errors. |
| Admin dashboard accessible | Open your admin URL prefix and sign in as the administrator. |
| Database connected | **Tools → Site Health** reports the database as OK. |
| Background processing running | **Tools → Background Processing** shows the schedule and queue worker as working. |
| Email configured | **Settings → Email** → send a test email; it arrives. |
| Cache working | **Settings → Cache** → cache statistics show the active adapter. |
| File permissions | `storage/` and its subdirectories are writable by the user that runs the application. |
| `.env` protected | `.env` is outside the web root and not readable by visitors. |

## First-release checklist

| Item | How to check |
|---|---|
| Application listed | The application appears in the repository and in **Apps** in the client dashboard. |
| Package downloadable | The application's page offers the main package for download. |
| Tier for sale | A pricing tier is active and its checkout page loads. |
| Free tier claimable | A signed-in user with a verified email can claim a free tier and receives a license. |

## First-license checklist

| Item | How to check |
|---|---|
| License issued | The license appears in **App licenses** (owner) or **My licenses** (holder). |
| Key and service ID present | Both are shown with copy buttons. |
| Activation works | Activating the license on a domain creates an activation record. |
| Limit enforced | Activating beyond the limit is refused. |
| Deactivation works | Deactivating frees the site. |
| License document downloadable | The license document (`.txt`) can be downloaded from **My licenses**. |

## What to do if something fails

| Symptom | Where to look |
|---|---|
| Installer cannot connect to the database | `php smliser installer test:db`; check `.env` database settings. |
| Emails not arriving | **Tools → Site Health**; **Settings → Email** → send a test email; check `storage/logs/error.log`. |
| Background jobs not running | **Tools → Background Processing**; confirm cron or the queue worker is set up. |
| Downloads return 404 | Confirm `SMLISER_APP_URL` is set and the document root points at `public/`. |
| License activation fails | Confirm the license key and service ID match; check the license is active and within its activation limit. |

Run `php smliser installer check` from the application folder to verify the server and the application files at any time.
