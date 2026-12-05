# Changelog

All notable changes to Smart License Server are listed here, newest first.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Changes waiting for a release go under **Unreleased**. When a version is
released, that section is renamed to the version and its date.

## [Unreleased]

### Added

- Service account API keys can be limited to some of their owner's apps, from the service account's edit page in Access control. A limited key answers "not found" for any other app and cannot create new apps. With no app ticked, a key works as before.
- Each app keeps an activity log of who did what to it, and through which channel (REST API, dashboard or command line). It records:
  - app creation, new versions and edits to the app's details;
  - status, owner and slug changes, including ownership transfers;
  - images uploaded or deleted;
  - artifacts uploaded, replaced, renamed or deleted.
- The admin page of an app has a new **Activity** panel with the 50 newest entries. The log is stored as `activity.log` in the app's folder and keeps the newest 500 entries.

### Security

- Renaming an app's slug now checks that the person making the change owns the app.

### Upgrade notes

- Database version 0.2.8 adds the `service_account_apps` table. The migration runs on update and can be reverted.
