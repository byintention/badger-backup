# BadgerBackup

WordPress plugin for scheduled and manual file + database backups.

## Identity

- Product and text domain: **BadgerBackup** / `badgerbackup`
- Bootstrap file: `badgerbackup.php` (version constant `BADGERBACKUP_VERSION`)
- PHP namespace: `BackupBadger\` — leftover from the rewrite name; **do not rename**
- Composer: `badgerbackup/badgerbackup`, PSR-4 `BackupBadger\` → `src/`
- PHP **8.3+**, WordPress **6.4+**
- Single-site, Linux, English only — no Multisite, no i18n wrappers, no cloud destinations, no Windows branches

## Current architecture

- Backup engines in tree: `PdoDumpEngine` (druidfi/mysqldump-php; gzip `.sql.gz` when zlib) and `ZipArchiveEngine`
- There is **no** `MysqldumpEngine`, `ZipCliEngine`, or `Process` class — do not recreate them unless explicitly asked
- Admin UI: Tools → Backups; vanilla JS in `assets/`
- WP-Cron frequencies: `badgerbackup_hourly` … `badgerbackup_monthly`, plus `manually`
- Option keys: `badgerbackup_*`. `Plugin` still migrates leftover `backupbadger_*` artifacts; keep that one-way

## MainWP

- **This repo is the child plugin only.** Child contract: `src/Integration/MainWP/MainWPHook.php`
- Dashboard companion is a **separate** plugin. Brief: `docs/mainwp-dashboard-companion-cursor-instructions.md`
- Child listens on `mainwp_child_extra_execution` when POST `action` is exactly `badgerbackup_status`. Do not use `bb_action`

## Historical files — do not implement from these

`.cursor/archive/` holds completed/draft plans. They describe BackupBadger-era filenames, CLI engines, and a drifted MainWP wire format. Treat them as history, not a backlog.

## Conventions

- `declare(strict_types=1);`, final classes, enums, typed and readonly properties, 4-space indent
- Admin and AJAX handlers: `current_user_can('manage_options')` then a `badgerbackup_*` nonce
- Do not put raw system paths, DB credentials, or engine stderr into admin notices
- After changing admin/AJAX, download/delete, storage paths, or MainWP: follow `.cursor/skills/plugin-security/SKILL.md`. Do not treat `.cursor/security-audit.md` as current (option names and engines there are stale).
- Tests: `composer test` (or `./run-tests.sh`) against the Local site that contains the plugin. See `TESTING.md`.
- Version lives in two places in `badgerbackup.php`: the `Version:` header and `BADGERBACKUP_VERSION`. Keep them in sync before tagging.
- Tags `v*` trigger `.github/workflows/release.yml`, which publishes `badgerbackup.zip` on GitHub. The tag without `v` must match both version strings.
- The in-plugin updater installs that asset from `api.github.com`. It does not install a source archive.
- After each completed task, append two lines to `docs/changelog.md` (create the file if missing):

```
YYYY-MM-DD
Summary in up to 30 words
```
