<?php

declare(strict_types=1);

namespace BackupBadger;

use BackupBadger\Backup\Engine\Database\PdoDumpEngine;
use BackupBadger\Backup\Engine\File\ZipArchiveEngine;

final class Requirements
{
    private const string MIN_PHP_VERSION = '8.3';
    private const string MIN_WP_VERSION = '6.4';

    public static function meetsMinimumVersions(): bool
    {
        return version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '>=')
            && version_compare(get_bloginfo('version'), self::MIN_WP_VERSION, '>=');
    }

    public static function isPathWritable(): bool
    {
        $dir = Storage\Path::backupDir();

        if (! is_dir($dir)) {
            return wp_mkdir_p($dir);
        }

        return is_writable($dir);
    }

    /**
     * Returns diagnostics for the admin page.
     *
     * @return array{
     *   php_version: string,
     *   wp_version: string,
     *   meets_versions: bool,
     *   pdo_available: bool,
     *   zip_archive_available: bool,
     *   path_writable: bool,
     *   backup_dir: string,
     *   warnings: list<string>,
     * }
     */
    public static function getDiagnostics(): array
    {
        $pdo = PdoDumpEngine::isAvailable();
        $zipArchive = ZipArchiveEngine::isAvailable();
        $pathWritable = self::isPathWritable();

        $warnings = [];

        if (! $pdo) {
            $warnings[] = 'PDO MySQL extension not available. A working mysqldump binary will be required for database backups.';
        }

        if (! $zipArchive) {
            $warnings[] = 'ZipArchive extension not available. A working zip binary will be required for file backups.';
        }

        if (! $pathWritable) {
            $warnings[] = 'Backup directory is not writable. Check file permissions.';
        }

        return [
            'php_version'          => PHP_VERSION,
            'wp_version'           => get_bloginfo('version'),
            'meets_versions'       => self::meetsMinimumVersions(),
            'pdo_available'        => $pdo,
            'zip_archive_available'=> $zipArchive,
            'path_writable'        => $pathWritable,
            'backup_dir'           => Storage\Path::backupDir(),
            'warnings'             => $warnings,
        ];
    }
}
