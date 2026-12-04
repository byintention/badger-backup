<?php

declare(strict_types=1);

namespace BackupBadger\Storage;

final class Path
{
    private const string SECRET_OPTION = 'badgerbackup_directory_key';
    private const int SECRET_LENGTH = 24;
    private const int DIR_PERMISSIONS = 0750;
    private const int FILE_PERMISSIONS = 0640;
    private const string BACKUP_DIR_PREFIX = 'badgerbackup-';

    private static ?string $backupDir = null;

    public static function root(): string
    {
        if (defined('ABSPATH')) {
            return untrailingslashit(ABSPATH);
        }

        return untrailingslashit($_SERVER['DOCUMENT_ROOT'] ?? getcwd());
    }

    public static function contentDir(): string
    {
        return untrailingslashit(WP_CONTENT_DIR);
    }

    public static function backupDir(): string
    {
        if (self::$backupDir !== null) {
            return self::$backupDir;
        }

        if (defined('BADGERBACKUP_PATH') && BADGERBACKUP_PATH) {
            self::$backupDir = untrailingslashit(BADGERBACKUP_PATH);

            return self::$backupDir;
        }

        $key = self::secretKey();
        self::$backupDir = self::contentDir() . '/' . self::BACKUP_DIR_PREFIX . $key;

        return self::$backupDir;
    }

    /**
     * Whether $path resolves inside the site root (symlink targets included).
     */
    public static function isInsideRoot(string $path): bool
    {
        $root = realpath(self::root());
        $real = realpath($path);

        if ($root === false || $real === false) {
            return false;
        }

        return $real === $root || str_starts_with($real, $root . '/');
    }

    /**
     * Applies all protections to the backup directory:
     * .htaccess, index.html, directory permissions.
     */
    public static function protect(string $dir): void
    {
        self::writeHtaccess($dir);
        self::writeIndex($dir);
        self::setPermissions($dir);
    }

    /**
     * Returns the stored secret key, generating one if it doesn't exist.
     * The key is used to create an unguessable backup directory name.
     */
    public static function secretKeyLength(): int
    {
        return self::SECRET_LENGTH;
    }

    public static function secretKey(): string
    {
        $key = get_option(self::SECRET_OPTION, '');

        if (is_string($key) && strlen($key) === self::SECRET_LENGTH) {
            return $key;
        }

        $key = self::generateSecureKey();
        update_option(self::SECRET_OPTION, $key, autoload: true);

        return $key;
    }

    /**
     * Deletes backup files older than a given age.
     *
     * @param int $maxAge Seconds. Files modified before (now - maxAge) are removed.
     * @return list<string> Paths of deleted files.
     */
    public static function cleanupStaleFiles(int $maxAge): array
    {
        $dir = self::backupDir();

        if (! is_dir($dir)) {
            return [];
        }

        $cutoff = time() - $maxAge;
        $deleted = [];

        $iterator = new \DirectoryIterator($dir);

        foreach ($iterator as $file) {
            if ($file->isDot() || $file->isDir()) {
                continue;
            }

            if (! self::isBackupFile($file->getFilename())) {
                continue;
            }

            if ($file->getMTime() < $cutoff) {
                $path = $file->getPathname();
                if (self::secureDelete($path)) {
                    $deleted[] = $path;
                }
            }
        }

        return $deleted;
    }

    /**
     * Safe segment derived from schedule ID for use in backup filenames.
     */
    public static function scheduleFilenameInfix(string $scheduleId): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $scheduleId);

        return 'bbsched' . $safe;
    }

    /**
     * @return list<\SplFileInfo> Newest first, only backups created for this schedule.
     */
    public static function listBackupsForSchedule(string $scheduleId): array
    {
        $needle = '-' . self::scheduleFilenameInfix($scheduleId) . '-';

        return array_values(array_filter(
            self::listBackups(),
            static fn (\SplFileInfo $f): bool => str_contains($f->getFilename(), $needle),
        ));
    }

    /**
     * Backups that predate schedule-scoped naming (no `-bbsched…-` in the filename).
     *
     * @return list<\SplFileInfo>
     */
    public static function listUnscopedBackups(): array
    {
        return array_values(array_filter(
            self::listBackups(),
            static fn (\SplFileInfo $f): bool => ! preg_match('/-bbsched[A-Za-z0-9_-]+-/', $f->getFilename()),
        ));
    }

    /**
     * Lists all backup files in the backup directory.
     *
     * @return list<\SplFileInfo>
     */
    public static function listBackups(): array
    {
        $dir = self::backupDir();

        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        $iterator = new \DirectoryIterator($dir);

        foreach ($iterator as $file) {
            if ($file->isDot() || $file->isDir()) {
                continue;
            }

            if (self::isBackupFile($file->getFilename())) {
                $files[] = clone $file;
            }
        }

        usort($files, static fn (\SplFileInfo $a, \SplFileInfo $b): int =>
            $b->getMTime() <=> $a->getMTime()
        );

        return $files;
    }

    /**
     * Sanitizes a backup filename from request input.
     *
     * Do not use {@see sanitize_file_name()} — WordPress may rewrite `.sql.gz` to `.sql_.gz`.
     */
    public static function sanitizeBackupFilename(string $filename): ?string
    {
        $filename = basename($filename);
        $filename = str_replace(["\0", "\r", "\n"], '', $filename);

        if ($filename === '' || $filename === '.' || $filename === '..') {
            return null;
        }

        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $filename)) {
            return null;
        }

        if (! self::isBackupFile($filename)) {
            return null;
        }

        return $filename;
    }

    /**
     * Validates that a filename is safe and resolves to a file inside the backup dir.
     * Returns the full real path, or null if validation fails.
     */
    public static function validateBackupPath(string $filename): ?string
    {
        $filename = self::sanitizeBackupFilename($filename);

        if ($filename === null) {
            return null;
        }

        $dir = self::backupDir();
        $candidate = $dir . '/' . basename($filename);

        if (! file_exists($candidate)) {
            return null;
        }

        $realDir = realpath($dir);
        $realFile = realpath($candidate);

        if ($realDir === false || $realFile === false) {
            return null;
        }

        if (! str_starts_with($realFile, $realDir . '/')) {
            return null;
        }

        return $realFile;
    }

    /**
     * Securely delete a backup file — overwrite with random bytes before unlinking
     * to reduce risk of recovery on shared hosting.
     */
    public static function secureDelete(string $path): bool
    {
        if (! file_exists($path)) {
            return false;
        }

        $realDir = realpath(self::backupDir());
        $realFile = realpath($path);

        if ($realDir === false || $realFile === false || ! str_starts_with($realFile, $realDir . '/')) {
            return false;
        }

        DownloadLink::revoke($realFile);

        $size = filesize($realFile);

        if ($size > 0) {
            $handle = fopen($realFile, 'cb');
            if ($handle !== false) {
                $remaining = $size;
                while ($remaining > 0) {
                    $chunk = min($remaining, 8192);
                    fwrite($handle, random_bytes($chunk));
                    $remaining -= $chunk;
                }
                fflush($handle);
                fclose($handle);
            }
        }

        return unlink($realFile);
    }

    /**
     * Removes the entire backup directory and its contents.
     * Used by uninstall.php for clean removal.
     */
    public static function removeBackupDir(): void
    {
        $dir = self::backupDir();

        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }

    /** The backup directory name is the secret protecting backups on non-Apache hosts; keep it out of logs. */
    public static function redactBackupDir(string $message): string
    {
        $dir = self::backupDir();
        $real = realpath($dir);
        $search = $real !== false && $real !== $dir ? [$real, $dir] : [$dir];

        return str_replace($search, '[backup-dir]', $message);
    }

    /** Clears the cached backup directory path (useful for testing). */
    public static function reset(): void
    {
        self::$backupDir = null;
    }

    private static function isBackupFile(string $filename): bool
    {
        $lower = strtolower($filename);

        if (str_ends_with($lower, '.sql.gz')) {
            return true;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, ['zip', 'sql'], strict: true);
    }

    /**
     * Removes orphaned .tmp files older than the given age (in seconds).
     * These are leftover from interrupted or failed backups.
     */
    public static function cleanupTempFiles(int $maxAge = 7200): void
    {
        $dir = self::backupDir();

        if (! is_dir($dir)) {
            return;
        }

        $cutoff = time() - $maxAge;

        foreach (new \DirectoryIterator($dir) as $file) {
            if ($file->isDot() || $file->isDir()) {
                continue;
            }

            if (str_ends_with($file->getFilename(), '.tmp') && $file->getMTime() < $cutoff) {
                @unlink($file->getPathname());
            }
        }
    }

    private static function writeHtaccess(string $dir): void
    {
        $htaccess = $dir . '/.htaccess';

        $content = <<<'HTACCESS'
            # BadgerBackup — deny all direct access
            <IfModule mod_authz_core.c>
                Require all denied
            </IfModule>
            <IfModule !mod_authz_core.c>
                Order deny,allow
                Deny from all
            </IfModule>
            HTACCESS;

        if (file_exists($htaccess) && file_get_contents($htaccess) === $content) {
            return;
        }

        file_put_contents($htaccess, $content, LOCK_EX);
        chmod($htaccess, self::FILE_PERMISSIONS);
    }

    private static function writeIndex(string $dir): void
    {
        $index = $dir . '/index.html';

        if (file_exists($index)) {
            return;
        }

        file_put_contents($index, '', LOCK_EX);
        chmod($index, self::FILE_PERMISSIONS);
    }

    private static function setPermissions(string $dir): void
    {
        chmod($dir, self::DIR_PERMISSIONS);
    }

    private static function generateSecureKey(): string
    {
        return bin2hex(random_bytes(self::SECRET_LENGTH / 2));
    }
}
