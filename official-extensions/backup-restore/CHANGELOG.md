# Changelog

## [Unreleased]

### Added
- Backup / Restore extension for Smart License Server.
- Full-installation, files-only and database backups.
- Local storage provider with remote:// URL support for S3, WebDAV, FTP, Google Drive and Dropbox (providers to be implemented).
- Optional encryption with installation key or per-backup passphrase.
- Scheduled backups (customizable frequency, time, retention).
- Admin page under Tools > Backups with JSON API.
- Console command: `php smliser backups <command>`.
- Maintenance-mode restore status endpoint for polling during full-root restore.
- Detached CLI child process for long-running backup/restore operations.
