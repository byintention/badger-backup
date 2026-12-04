# Plugin Check assessment

Report generated 2026-11-27 15:58:36 against BadgerBackup. Plugin Check applies the WordPress.org directory ruleset and reports violations as errors. BadgerBackup ships from GitHub and writes large backup files under `wp-content`, so most of these findings are policy or the wrong tool for this code. They do not describe bugs.

The main plugin file already declares `License: GPL-2.0-or-later` and `Version: 0.5.0`. There is no `readme.txt`.

## Worth fixing only for a WordPress.org submission

**Custom updater.** `GithubUpdater` hooks `site_transient_update_plugins`. WordPress.org forbids that because updates must come from the directory. For a GitHub release feed it is the right mechanism. Remove it only for an .org build.

**`README.md` headers.** “Tested up to”, “License”, and “Stable Tag” are `readme.txt` headers. Plugin Check does not read a Markdown README. Irrelevant unless you add a `readme.txt` whose Stable Tag is `0.5.0`.

**`parse_url()` in `Backup.php`.** `wp_parse_url()` is the WordPress equivalent. On PHP 8.3 the old cross-version bugs do not apply, and the host is then stripped to `[A-Za-z0-9_-]`. Style only.

## False positives

**Escaping exceptions.** The messages are fixed strings. The ZipArchive one interpolates an integer error code from `ZipArchive::open()`. `$e` is the previous exception, passed to the logger, and the public message is `PDO database dump failed` or `File backup failed`. Nothing here is printed to the browser.

**`$payload` in `Actions.php`.** That echo is `wp_json_encode(['success' => true, 'started' => true])` with `Content-Type: application/json`, then the request is closed so the backup can continue. `esc_html()` would corrupt the JSON.

**`$chunk` in the download handler.** That is a 1 MiB binary read of a zip or `.sql.gz`, sent as an attachment. Escaping it would corrupt the file. `WP_Filesystem` would also pull the whole archive into memory.

**`NextBackupSummary` on the tools page.** The sniff sees an echo of a method return. `htmlParagraph()` already wraps the text in `esc_html()`:

```php
public static function htmlParagraph(Schedule $schedule): string
{
    $text = self::plainText($schedule);

    return '<p class="description">' . esc_html($text) . '</p>';
}
```

**PDO.** A SQL dump cannot go through `$wpdb`. `PdoDumpEngine` needs a real PDO connection for `SHOW TABLES` and for `druidfi/mysqldump-php` (single-transaction, routines, gzip). `$wpdb` buffers rows and cannot produce that dump. Backup plugins get this sniff routinely; a `phpcs:disable` with a short comment is the usual .org response.

**`WP_CONTENT_DIR` plus `rename()` in `Plugin.php`.** This is a one-time rename of `wp-content/backupbadger-{key}` to `wp-content/badgerbackup-{key}`. That directory is outside the plugin folder, which is what you want, because an upgrade deletes the plugin directory. The sniff saw `WP_CONTENT_DIR` and assumed the write was inside the plugin.

## Advice that would make backups worse

`unlink`, `rename`, `fopen` / `fwrite` / `fread` / `fclose`, `rmdir`, `chmod`, and `is_writable` are flagged because Plugin Check prefers `wp_delete_file()` and `WP_Filesystem`.

- `rename()` of the finished `.tmp` archive is there so the final file appears only after a successful run, as an atomic rename on the same filesystem. `WP_Filesystem::move()` can copy and delete, which is not atomic and is painful on a multi-gigabyte zip. It also needs filesystem credentials that are not available during cron.
- `wp_delete_file()` runs the `delete_file` filter, so another plugin can refuse the deletion. Temp cleanup, failed-run cleanup, and `secureDelete()` need an unconditional unlink after the path has already been checked.
- `secureDelete()` opens the file in place and overwrites it with `random_bytes` before unlinking. `WP_Filesystem` has no equivalent.
- `chmod` to `0750` / `0640` and `is_writable()` are on the secret backup directory. `is_writable()` is a diagnostic, and the filesystem API is not initialized there.

Direct filesystem calls are the correct implementation for this plugin. For an .org submission, suppress those sniffs with a comment at each site, and treat the updater and `readme.txt` items as the only real policy gaps.
