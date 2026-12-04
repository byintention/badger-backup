# Cursor instructions: MainWP Dashboard companion (`badgerbackup-mainwp`)

Give this whole file to a **new Cursor chat** that has a **new/empty workspace** (or a dedicated repo folder) for the **dashboard-only** plugin. Do **not** implement this inside the BadgerBackup child plugin repo except for reference.

---

## Goal

Build a **standalone WordPress plugin** installed **only on the MainWP Dashboard** site. It registers as a **MainWP Extension**, fetches read-only backup status from **each connected child** that runs **BadgerBackup**, and shows:

1. A **MainWP dashboard widget** — compact per-site table (last backup signal, schedule count / health hint, errors).
2. A **full extension admin page** — sortable / filterable per-site, per-schedule table, **bulk refresh**, explicit per-site error states.

**Out of scope for v1:** remote Run Now, Cancel, Delete, email/Slack, Multisite.

---

## Child site contract (already implemented — do not change)

BadgerBackup on **child** sites registers `mainwp_child_extra_execution`. Source of truth in the BadgerBackup repo:

- `src/Integration/MainWP/MainWPHook.php`

Behavior:

1. MainWP Child runs callable **`extra_execution`** (POST `function=extra_execution`). It applies:

   `apply_filters( 'mainwp_child_extra_execution', $information, $_POST )`

   then `MainWP_Helper::write( $information )`. See MainWP Child:

   - <https://github.com/mainwp/mainwp-child/blob/main/class/class-mainwp-child-callable.php> (search `extra_execution`).

2. Your dashboard request **must** include in the POST body (merged from `$params` when using `mainwp_fetchurlauthed`):

   - **`action`** = exactly **`badgerbackup_status`** (PHP constant `BackupBadger\Integration\MainWP\MainWPHook::REQUEST_ACTION` on the child).

3. The child merges the status payload under the key **`badgerbackup`** (`MainWPHook::RESPONSE_KEY`). Value shape:

```json
{
  "badgerbackup": {
    "schema_version": 1,
    "plugin_version": "0.3.8",
    "schedules": [
      {
        "id": "string",
        "title": "string",
        "type": "complete|database|file",
        "frequency": "badgerbackup_daily|…|manually",
        "frequency_label": "string",
        "max_backups": 3,
        "start_time": "HH:MM",
        "start_day": 0,
        "next_run_ts": 1234567890,
        "is_running": false,
        "run_status": null,
        "latest_backup_at": 1234567890,
        "recent_backups": [
          { "file": "basename.zip", "size": 123, "modified": 1234567890 }
        ]
      }
    ]
  }
}
```

Notes:

- `run_status` is `{ "action": string, "progress": int }` or `null`.
- `recent_backups` is capped (max 5) and uses **filenames only** (no full paths).
- If **`action`** ≠ `badgerbackup_status`, the child returns `$information` unchanged (no `badgerbackup` key).

Implement the companion to **parse `schema_version` and `plugin_version`**, enforce a **minimum BadgerBackup child version** constant in the companion, and show a clear UI state when the child is too old or `schema_version` is newer than the companion understands.

---

## Dashboard: how to fetch from a child

1. **Verify the real `mainwp_fetchurlauthed` signature** for the MainWP Dashboard version you target. In MainWP Dashboard source, `MainWP_System_Handler` registers:

   `add_filter( 'mainwp_fetchurlauthed', …, 10, 6 );`

   Open `class-mainwp-system-handler.php` and read `filter_fetch_url_authed` — it delegates to `MainWP_Extensions_Handler::hook_fetch_url_authed`. Typical extension usage passes **plugin file path**, **child key**, **website id**, **`$what`**, **`$params`**.

2. For this integration, **`$what`** must be **`extra_execution`** (the Child callable name).

3. **`$params`** must include at least **`action` => `badgerbackup_status`** so the child filter runs. Any other keys must match what MainWP merges into the signed POST (confirm by reading `MainWP_Connect::fetch_url_authed` / child `parse_init` for your MainWP version).

4. The return value is whatever MainWP decodes from the child response — normalize to an **array**, then read **`['badgerbackup']`** (after handling MainWP error shapes like `error` / `errorCode` keys if present).

5. **Never** call the child over HTTP yourself; always go through **`mainwp_fetchurlauthed`** so signing and capability checks stay correct.

---

## Companion plugin structure (suggested)

New top-level folder, e.g. `badgerbackup-mainwp/`:

- `badgerbackup-mainwp.php` — plugin header, autoload, boot.
- `composer.json` — PSR-4 `BadgerBackupMainWP\` → `src/`.
- `src/Plugin.php` — hooks `plugins_loaded`, registers extension + admin UI.
- `src/Extension.php` — `mainwp_getextensions`, `mainwp_extension_enabled_check`, slug, name, child key generation (follow MainWP extension boilerplate from their docs or an official sample extension).
- `src/Sites/StatusClient.php` — wraps `apply_filters( 'mainwp_fetchurlauthed', … )` for one site; returns a **normalized result object** (see below).
- `src/Cache/StatusCache.php` — `get_site_transient` / `set_site_transient` (or `transient_*` if not multisite dashboard), **~5 minute TTL**, key includes site id + maybe schema version.
- `src/Status/HealthRules.php` — green / amber / red from `latest_backup_at` vs schedule `frequency` (plan: ~1.25× / 2× window); **grey** when fetch failed or payload missing.
- `src/Admin/DashboardWidget.php` + `src/Admin/AdminPage.php` + `views/*.php` — UI; escape all output.
- `src/Admin/Ajax.php` — optional bulk refresh with **staggered** requests to avoid throttling.
- Optional: `src/Update/GithubUpdater.php` — mirror pattern from BadgerBackup `badgerbackup.php` if you ship updates from GitHub (parameterise repo URL / slug).

---

## Normalized per-site result (required)

Every fetch should resolve to one of:

- `success` — payload present; parse `badgerbackup` + `schema_version` + `plugin_version`.
- `not_installed` — BadgerBackup not active / no payload (define heuristics: missing key vs empty schedules vs HTTP error body).
- `error` — MainWP returned error array or unreadable response.
- `timeout` — request timed out.
- `version_too_old` — child `plugin_version` &lt; companion’s `BADGERBACKUP_MAINWP_MIN_BB_VERSION`.
- `schema_unsupported` — child `schema_version` &gt; companion’s max supported schema.

**UI rule:** Never show “all healthy” if any site is `error` / `timeout` — show a **summary strip** (e.g. “3 of 12 sites failed”) **and** per-row badges.

---

## Caching

- Default **5 minutes** TTL per site after a successful parse.
- “Refresh” / bulk refresh should bypass or delete that site’s transient.
- Optionally shorten TTL in `WP_DEBUG` for development.

---

## Security & hardening

- Companion: **capability** checks (`manage_options` or whatever MainWP extensions use for your pages — match MainWP patterns).
- Sanitize **all** values echoed from child JSON (`esc_html`, `esc_attr`, `wp_kses_post` only where needed).
- Child hook already ignores unknown `action` values — dashboard must **only** send `badgerbackup_status` for status reads.

---

## Testing checklist

1. Dashboard + Child connected; child has BadgerBackup **active** with 1+ schedules — extension page shows rows; widget shows summary.
2. Child deactivates BadgerBackup — row shows **not installed** (or equivalent), not a fatal error.
3. One child **unreachable** or forced timeout — partial failure UI + summary strip; other sites still render.
4. Child on **old** BadgerBackup version (simulate by lowering min version constant) — `version_too_old` message.
5. Dashboard site **without** MainWP — companion should no-op or show admin notice, not white-screen.

---

## Reference files (BadgerBackup repo, read-only)

- Child hook: `src/Integration/MainWP/MainWPHook.php`
- Plan / product notes: `~/.cursor/plans/mainwp_integration_40fdb1ff.plan.md` (if available on machine)

---

## Deliverable

A zip-installable plugin **`badgerbackup-mainwp`** with readme: install location (Dashboard only), dependency (MainWP Dashboard + connected children), minimum BadgerBackup version, and how status fetching works (`extra_execution` + `action=badgerbackup_status` + `badgerbackup` response key).
