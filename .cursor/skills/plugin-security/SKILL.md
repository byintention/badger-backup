---
name: plugin-security
description: Reviews BadgerBackup PHP changes for nonce and capability gaps, backup-path traversal, directory protection, download headers, and MainWP wire-format safety. Use when adding or changing admin or AJAX handlers, download/delete flows, storage paths, MainWP integration, or when the user asks for a security review of this plugin.
---

# BadgerBackup security review

Read this skill before changing auth, file I/O, or MainWP. Review and fix only — do not write exploits, payloads, or attack procedures.

Code in `src/` is the source of truth. Ignore `.cursor/security-audit.md` and `.cursor/archive/` for current option names, engines, and MainWP keys.

## Workflow

1. Identify new or changed `admin_post_*`, `wp_ajax_*`, Heartbeat, download/delete, `Storage\Path`, and `MainWPHook` code.
2. Walk the checklist below against those diffs (and existing helpers they call).
3. Fix gaps in the same change when you are already editing that code.
4. Report leftover issues as Critical / Should fix / Note, with file and handler names.

## Checklist

**Auth**
- Capability `manage_options` before any work (`Actions::CAPABILITY` / `verifyRequest()`).
- Nonce on every mutating or file-serving request. `admin_post`: `verifyRequest('badgerbackup_*')`. AJAX: `check_ajax_referer` (`badgerbackup_run_async` or `badgerbackup_ajax`).
- New handlers must be registered in `Actions::register()` with a unique nonce action; forms need a matching `wp_nonce_field()`.

**Backup files**
- Resolve files only through `Path::validateBackupPath()` / `Path::sanitizeBackupFilename()`. Do not use `sanitize_file_name()` on `*.sql.gz` (WordPress can rewrite it to `.sql_.gz`).
- Allowed extensions: `.zip`, `.sql`, `.sql.gz`. Reject `..`, null bytes, paths.
- `realpath()` must stay under the backup directory (`str_starts_with($realFile, $realDir . '/')`).
- Deletes go through `Path::secureDelete()` (prefix check, then overwrite + unlink).
- New directories: `Path::protect()` (`.htaccess`, `index.html`, `0750` / `0640`). Secret option is `badgerbackup_directory_key`.

**Download**
- Strip `"`, `\r`, `\n` from `Content-Disposition` filenames.
- Stream; do not `readfile()` unbounded into memory.

**Output and input**
- Admin notices: hardcoded strings only — no paths, DB credentials, or engine stderr.
- Schedule fields: enums / `absint()` clamps / `sanitize_*`. Excludes must keep rejecting `..`.
- Views: `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`.

**MainWP**
- Child remains read-only status. No remote run/cancel/delete over MainWP.
- POST `action` = `badgerbackup_status` only. Do not add `bb_action`. Filenames in the payload, never full paths.

**Do not add**
- Cloud destinations, webhooks, email of backups, or unsandboxed shell commands from user input.

## Report format

```
Critical: ...
Should fix: ...
Note: ...
```

If the diff is clean, say so in one sentence and list what you checked.
