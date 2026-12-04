# BadgerBackup

Simple backup plugin for WordPress with scheduled backup of files and database.

Allows exclusion of folders to reduce backup size.

Logs backup downloads to Simple History plugin in format compatible with WP CareHub.

Updates are offered in wp-admin from the [GitHub releases](https://github.com/byintention/badger-backup/releases). WordPress installs `badgerbackup.zip` from the latest release.

Database dumps are gzip-compressed (`.sql.gz`) when zlib is available. Complete backups store the gzip SQL inside the `.zip` archive.

## Restoring backups

### Database-only backup (`.sql.gz`)

```bash
gunzip -c your-site-database-2026-01-01-120000.sql.gz | mysql -u USER -p DATABASE
```

Or decompress first, then import the `.sql` file via phpMyAdmin or your preferred tool.

Older backups may be plain `.sql` files.

### Complete backup (`.zip`)

1. Unzip the archive.
2. Find the `*-database-*.sql.gz` file inside (older archives may contain plain `*-database-*.sql`).
3. Decompress and import as above.

Disable gzip with `add_filter( 'badgerbackup_database_gzip', '__return_false' );` in a custom plugin or theme.

## Warning

Single site only — do not install on WordPress Multisite installs.
