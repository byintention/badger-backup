# BadgerBackup technical overview

BadgerBackup is a single-site WordPress plugin that writes file and database backups to a secret directory under `wp-content`. Schedules run on WP-Cron or on demand from **Tools → BadgerBackup**. There is no restore UI, no cloud destination, and no Multisite support.

PHP **8.3+** and WordPress **6.4+** are required. The product slug is `badgerbackup`. PHP classes live in the `BackupBadger\` namespace (a leftover from an earlier name) and autoload from `src/` via Composer (`badgerbackup/badgerbackup`).

## Boot

`badgerbackup.php` defines `BADGERBACKUP_VERSION`, `BADGERBACKUP_FILE`, `BADGERBACKUP_DIR`, and the GitHub release URLs, then loads `vendor/autoload.php`. If Composer dependencies are missing, or PHP/WordPress are below the minimum, it prints an admin notice and stops. Activation that fails the version check deactivates the plugin.

`Plugin::boot()` then:

1. Migrates leftover BackupBadger options, cron, transients, and the backup folder once (`badgerbackup_legacy_backupbadger_purged`).
2. Stores `badgerbackup_version` when the installed option is older than the running plugin.
3. Registers custom cron intervals on `init`.
4. Hooks `badgerbackup_schedule_hook` so WP-Cron can dispatch a schedule id.
5. Registers the MainWP Child status filter.
6. In wp-admin, loads the Tools page and the `admin-post` / `admin-ajax` handlers.

Activation creates the backup directory and writes its protections. Deactivation unschedules every schedule’s cron event. The files stay until uninstall.

## Layout

| Area | Classes | Role |
| --- | --- | --- |
| Lifecycle | `Plugin`, `Requirements` | Boot, version gate, diagnostics |
| Schedules | `Schedule`, `ScheduleRegistry`, `Frequency` | One option per schedule, one cron event per automatic schedule |
| Run | `Backup`, `BackupType`, `Excludes`, `Status` | Orchestrates a single backup and records progress |
| Engines | `PdoDumpEngine`, `ZipArchiveEngine` | Database dump and zip. Both implement `EngineInterface` |
| Storage | `Path` | Secret directory, listing, download validation, secure delete |
| Admin | `AdminPage`, `Actions`, `NextBackupSummary`, `src/Admin/views/` | Tools page, form and AJAX handlers |
| Integrations | `MainWPHook`, `SimpleHistoryLog`, `GithubUpdater`, `Logger` | Status payload, download audit, updates, debug log |

Admin UI script and styles are vanilla assets in `assets/`. Database dumps use `druidfi/mysqldump-php`.

## Schedules

Each schedule is one autoload-off option, `badgerbackup_schedule_{id}`. New ids are the current Unix timestamp. The stored array is:

| Key | Meaning |
| --- | --- |
| `type` | `complete`, `database`, or `file` (`BackupType`) |
| `reoccurrence` | A `Frequency` value (`badgerbackup_hourly` … `badgerbackup_monthly`, or `manually`) |
| `max_backups` | How many finished archives to keep for this schedule (1–100 from the form; default 3) |
| `excludes` | Extra relative paths or globs, one rule per line |
| `start_time` | `HH:MM` in the site timezone |
| `start_day` | Weekday 1–7 for weekly/fortnightly, day-of-month 1–28 for monthly, otherwise 0 |

`ScheduleRegistry` finds ids with a `LIKE` on `badgerbackup_schedule_%` and builds a `Schedule` for each. There is no separate schedules table.

Automatic frequencies are added to `cron_schedules` and scheduled with `wp_schedule_event()` on the hook `badgerbackup_schedule_hook`, passing the schedule id as the only argument. `manually` stores no cron event. Saving type, frequency, start time, or start day clears the old event and calculates the next start:

- Monthly: the configured day of the month (capped at the length of that month) at `start_time`.
- Weekly and fortnightly: the configured weekday at `start_time`. The recurrence interval (7 or 14 days) comes from the cron schedule, not from this first timestamp.
- Hourly, twice daily, and daily: the next `start_time`. The cron interval then repeats from that timestamp (so “hourly” still starts at the chosen minute).

Cron argument matching is strict. Lookups try the string id and, when the id is all digits, the integer id, so older events still resolve.

When the hook fires, the registry loads that schedule and calls `Schedule::run()`. A missing id is logged and ignored.

## A backup run

`Schedule::run()` refuses to start when a live lock is already held. Otherwise it:

1. Sets transient `badgerbackup_running_{id}` (8 hour TTL).
2. Opens a `Status` writer. Every status write refreshes that transient.
3. Deletes `.tmp` files in the backup directory older than two hours.
4. Builds `Excludes` from built-in defaults plus the schedule’s rules.
5. Runs `Backup::run()`.
6. Deletes archives for this schedule beyond `max_backups`, oldest first, using a secure overwrite-then-unlink.
7. Clears the status file and the lock in a `finally` block.

Failures are written to the PHP error log with the backup directory path redacted. The method returns `null`. Warnings from the engines are logged the same way and do not fail the run.

`Backup::run()` writes to a sibling `.tmp` path and `rename()`s it to the final name only after success. A crash or exception unlinks the temp files, so incomplete backups do not show up in the list.

Order of work:

1. **Files**, when the type includes them. `ZipArchiveEngine` zips the site root into `{host}-bbsched{id}-files-{Y-m-d-His}.zip.tmp`.
2. **Database**, when the type includes it. `PdoDumpEngine` writes `{host}-bbsched{id}-database-{timestamp}.sql.gz.tmp` (or `.sql.tmp` when gzip is off).
3. **Complete** backups add the dump into the zip under the dump’s basename, delete the standalone SQL file, and keep only the zip.

The host segment is `home_url()`’s host with characters outside `[A-Za-z0-9_-]` replaced by `-`. The schedule infix is `bbsched` plus the id with the same character filter (`Path::scheduleFilenameInfix()`). Rotation and the per-schedule list match on `-bbsched{id}-`. Files that predate that naming (no `-bbsched…-` segment) are listed separately as legacy backups and are not rotated with a schedule.

## Engines

### Files — `ZipArchiveEngine`

Requires the PHP `ZipArchive` class. It walks `ABSPATH` with `Excludes::filterIterator()`, which drops anything whose `realpath` is outside the site root (symlink targets included) and anything matching an exclude rule.

Each file is stored under its path relative to the site root. Unreadable files and files larger than 2,147,483,647 bytes are skipped and recorded as warnings. Empty directories that survive the filter are added with `addEmptyDir`. Every 50 files the engine extends the time limit and updates progress. Every 500 files it closes and reopens the archive to flush memory, then heartbeats the status file. The zip is rejected if it is missing, empty, or has no entries.

`set_time_limit()` calls are best-effort. Hosts that disable it simply no-op.

### Database — `PdoDumpEngine`

Requires `pdo`, `pdo_mysql`, and `Druidfi\Mysqldump\Mysqldump`. The DSN is built from `DB_HOST` (host, optional `:port`, or `:socket`), `DB_NAME`, and `DB_CHARSET` (default `utf8mb4`). Credentials are `DB_USER` and `DB_PASSWORD`.

Dump settings: `add-drop-table`, `single-transaction`, no `lock-tables`, routines, extended inserts, add-locks, and disable-keys. Gzip is on when the `badgerbackup_database_gzip` filter returns true (the default) and `gzopen` exists. Returning false from that filter writes a plain `.sql` file. If gzip was requested but zlib is missing, the dump is uncompressed and a warning is recorded.

An info hook updates status as each table finishes, and heartbeats between tables. The dump file must exist and be non-empty. Errors thrown to the admin are generic; the underlying message goes to the error log with the backup directory redacted.

## Excludes

Defaults always include `.git`, `.svn`, `.DS_Store`, `Thumbs.db`, `.idea`, `.vscode`, and the backup directory itself when it sits inside the site root.

User rules are relative. Leading and trailing slashes are stripped. Empty rules, `.`, `..`, null bytes, and any rule containing `..` are dropped. A rule matches the exact relative path, that path as a directory prefix, or the same name as a path component. A `*` is a single path-segment glob (`[^/]*`). Matching is case-insensitive. The backup directory is excluded so a run does not archive previous backups.

## Status, locks, and cancel

Progress lives in `{backup-dir}/.backup-status-{id}.json` (the id is stripped to `[A-Za-z0-9_-]`). Each write stores `action`, `progress`, `timestamp`, the worker `pid`, and on Linux a process-start token from `/proc/{pid}/stat`. Progress `-1` means “no percentage”; the admin UI shows a spinner. File backups report 0–100 from the pre-counted file total. Database and finalise steps use `-1`.

`Schedule::isRunning()` is true when that file exists, its timestamp is inside the 8 hour window, and (when `posix_kill` exists) the recorded pid is still alive and still the same process. A dead pid or a reused pid with a different start token is stale. A stale lock is cleared so the next run can start. The transient TTL is only a backstop; heartbeats refresh it for long jobs.

Cancel (Tools page, `admin-post`) sends `SIGTERM` only when `posix_kill` exists, the pid is still alive, `/proc/{pid}/cmdline` contains `php`, and the start token still matches. It then deletes the status file and the running transient. It does not wait for the worker to exit, and it does not delete the `.tmp` archive; the next run’s temp cleanup removes `.tmp` files older than two hours.

## Storage

The default directory is `wp-content/badgerbackup-{key}`. `{key}` is 24 hex characters from `random_bytes`, stored in the autoloaded option `badgerbackup_directory_key`. Defining `BADGERBACKUP_PATH` overrides the directory and skips the secret name.

`Path::protect()` writes an `.htaccess` that denies all access, an empty `index.html`, and `chmod`s the directory to `0750` (guard files `0640`). On hosts that do not honor `.htaccess`, the unguessable directory name is the access control. That name is stripped from log messages (`[backup-dir]`).

Listing accepts `.zip`, `.sql`, and `.sql.gz` only. `.tmp` and the status JSON are not backups.

Download and delete never trust a raw path. The filename must be a basename matching `^[a-zA-Z0-9][a-zA-Z0-9._-]*$` and a known backup extension. `realpath` of the file must stay inside `realpath` of the backup directory. `sanitize_file_name()` is intentionally not used: WordPress can rewrite `.sql.gz` to `.sql_.gz`.

`secureDelete()` overwrites the file with `random_bytes` in 8 KiB chunks, then unlinks it. That reduces leftover data on shared disks; it is not a cryptographic wipe.

## Admin

The page is `tools.php?page=badgerbackup`, capability `manage_options`. One tab per schedule, plus a tab to create one. The active tab is the `tab` query argument.

Every state-changing handler checks `manage_options` and a `badgerbackup_*` nonce.

| Entry | Action | What it does |
| --- | --- | --- |
| Run now (no JS) | `admin-post` `badgerbackup_run` | Redirects, then `fastcgi_finish_request()` (or flush) and runs in the same PHP process |
| Run now (JS) | AJAX `badgerbackup_run_async` | Same pattern: JSON `started: true`, close the request, then `Schedule::run()` |
| Progress | Heartbeat `badgerbackup_schedule_id`, and AJAX `badgerbackup_get_schedule_status` | Reads the status file. The poll also returns fresh backups-table HTML |
| Cancel | `admin-post` `badgerbackup_cancel` | SIGTERM + clear status and lock |
| Download | POST `admin-post` `badgerbackup_download` | Publishes a two-hour hardlink and lets the web server send the file. LiteSpeed uses `X-LiteSpeed-Location`. Other servers receive a 303 to that link. PHP streams the file only when a link cannot be published |
| Delete backup | `admin-post` or AJAX | `Path::secureDelete()` |
| Save / delete schedule | `admin-post` or AJAX (delete) | Writes the option and reschedules cron, or unschedules and deletes the option |

The script in `assets/badgerbackup.js` intercepts the Run form, posts `badgerbackup_run_async`, then polls `badgerbackup_get_schedule_status` every two seconds until `running` is false. Heartbeat is switched to the fast interval while a run is in progress. Downloads stay a real form POST, targeted at a hidden frame so the tools page stays put. The handler writes a hardlink at `uploads/badgerbackup-dl/{token}/{filename}` (mode 0644 for those two hours; the backup directory stays 0750). Cleanup restores mode 0640 and unlinks the public name. Deleting a backup revokes its public names first so a hardlink cannot keep the inode alive.

`NextBackupSummary` prints the next run time and a rough size estimate. The estimate is cached for one hour in `badgerbackup_est_{id}` and cleared when the schedule is saved.

`Requirements::getDiagnostics()` is shown on the page: PHP and WordPress versions, PDO, gzip, ZipArchive, and whether the backup directory is writable. Notices do not include filesystem paths, database credentials, or engine stderr.

## MainWP

This repository is the child plugin only. `MainWPHook` listens on `mainwp_child_extra_execution`. When the signed POST `action` is exactly `badgerbackup_status`, it adds a `badgerbackup` key to the payload MainWP Child returns:

- `schema_version` (currently `1`)
- `plugin_version`
- `schedules`: id, title, type, frequency, retention, start time and day, next run timestamp, whether a run is in progress (action and progress only), latest backup time, and up to five recent files (filename, size, mtime)

The child does not start or delete backups over this channel. The dashboard companion is a separate plugin; its brief is `docs/mainwp-dashboard-companion-cursor-instructions.md`.

## Other integrations

**Simple History.** A successful download fires `simple_history_log` with the message `User downloaded backup file {backup_filename}` and context `action_type`, filename, user id, size, and `backup_type` (`database` for `.sql` / `.sql.gz`, otherwise `files`). The message contains the word “backup” so WP CareHub’s backup query can see the row. The action is a no-op when Simple History is not active.

**Updates.** `GithubUpdater` filters `site_transient_update_plugins` and `plugins_api`. It reads the latest release from `https://api.github.com/repos/byintention/badger-backup/releases/latest`, caches it for 12 hours (`badgerbackup_github_release`; 30 minutes after a failure), and installs only an asset named `badgerbackup.zip` whose URL starts with `https://github.com/byintention/badger-backup/releases/download/`. Tags matching `v*` build that zip in `.github/workflows/release.yml`. The build fails when the tag does not match both version strings in `badgerbackup.php`.

**Debug log.** `Logger` writes JSON lines to the PHP error log only when `BADGERBACKUP_DEBUG` is defined and true. Normal failures still use `error_log()` from the schedule and the engines.

## Options and uninstall

| Option / transient | Purpose |
| --- | --- |
| `badgerbackup_version` | Last booted plugin version |
| `badgerbackup_directory_key` | 24-character directory secret (autoloaded) |
| `badgerbackup_schedule_{id}` | One schedule (not autoloaded) |
| `badgerbackup_legacy_backupbadger_purged` | One-time migration flag |
| `badgerbackup_running_{id}` | In-progress lock |
| `badgerbackup_est_{id}` | Next-backup size estimate |
| `badgerbackup_github_release` | Cached GitHub release |

`uninstall.php` (only when `WP_UNINSTALL_PLUGIN` is set) deletes schedule options, clears `badgerbackup_schedule_hook`, deletes the options above plus leftover `backupbadger_*` keys, deletes `badgerbackup_` and `backupbadger_` transients, and removes the backup directory and its files. Deactivation does not delete backups.

## What a backup contains

| Type | File | Contents |
| --- | --- | --- |
| Files only | `…-files-{timestamp}.zip` | Site files under paths relative to `ABSPATH`, after excludes |
| Database only | `…-database-{timestamp}.sql.gz` or `.sql` | SQL dump. Gzip when zlib is available and the filter allows it |
| Complete | `…-files-{timestamp}.zip` | The file tree plus the database dump stored inside the zip. The standalone SQL file is removed |

Older database files and older complete archives may contain plain `.sql`. Restore is manual: unzip if needed, then `gunzip -c` into `mysql`, or import the `.sql` with another client. See `README.md`.

## Scope that is fixed

Single site, Linux, English UI strings with no i18n wrappers. No Windows code paths, no Multisite, no remote storage. File backups need `ZipArchive`. Database backups need PDO MySQL. There is no `mysqldump` or `zip` CLI engine in this tree.
