<?php

declare(strict_types=1);

namespace BackupBadger\Storage;

/**
 * Publishes a backup as a short-lived static file so the web server can send it.
 *
 * LiteSpeed answers a large PHP response with 413 ("The request body is over the
 * maximum size allowed") once the archive exceeds the server body-size cap.
 * A hardlink under the uploads directory is a normal static GET. The link is
 * removed after two hours. While it exists the inode is world-readable; the
 * secret backup directory stays mode 0750, and cleanup restores mode 0640.
 */
final class DownloadLink
{
    private const int LIFETIME = 7200;
    private const int DIR_MODE = 0755;
    private const int PUBLIC_FILE_MODE = 0644;
    private const int BACKUP_FILE_MODE = 0640;
    private const string DIR_NAME = 'badgerbackup-dl';

    /**
     * Publish $realPath and return its public URL, or null when that is not possible.
     * $realPath must already be a validated backup file.
     */
    public static function issue(string $realPath): ?string
    {
        self::cleanup();

        $validated = Path::validateBackupPath(basename($realPath));

        if ($validated === null || $validated !== $realPath || ! is_file($validated)) {
            return null;
        }

        $filename = basename($validated);
        $root = self::ensureRoot();

        if ($root === null) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        $tokenDir = $root . '/' . $token;

        if (! mkdir($tokenDir, self::DIR_MODE) && ! is_dir($tokenDir)) {
            return null;
        }

        chmod($tokenDir, self::DIR_MODE);

        $dest = $tokenDir . '/' . $filename;

        if (! self::publish($validated, $dest)) {
            @rmdir($tokenDir);

            return null;
        }

        $url = self::urlFor($dest);

        if ($url === null || self::internalUri($url) === null) {
            self::unlinkPublished($dest);
            @rmdir($tokenDir);

            return null;
        }

        return $url;
    }

    public static function cleanup(int $maxAge = self::LIFETIME): void
    {
        $root = self::trustedRoot();

        if ($root === null) {
            return;
        }

        clearstatcache();

        $deleteAll = $maxAge <= 0;
        $cutoff = time() - max(0, $maxAge);

        foreach (new \DirectoryIterator($root) as $tokenDir) {
            if ($tokenDir->isDot() || ! $tokenDir->isDir()) {
                continue;
            }

            $name = $tokenDir->getFilename();

            if (! preg_match('/^[a-f0-9]{32}$/', $name)) {
                continue;
            }

            $path = $tokenDir->getPathname();

            if ($tokenDir->isLink()) {
                if ($deleteAll || $tokenDir->getMTime() < $cutoff) {
                    @unlink($path);
                }

                continue;
            }

            if (! $deleteAll && $tokenDir->getMTime() >= $cutoff) {
                continue;
            }

            self::removeTokenDir($root, $path);
        }
    }

    /**
     * Drop public names for this backup before the file is overwritten or removed.
     * A hardlink shares the inode, so wiping the backup while a public name remains
     * would leave the archive reachable and still occupying disk.
     */
    public static function revoke(string $realFile): void
    {
        $filename = Path::sanitizeBackupFilename(basename($realFile));

        if ($filename === null) {
            return;
        }

        $root = self::trustedRoot();

        if ($root === null) {
            return;
        }

        foreach (new \DirectoryIterator($root) as $tokenDir) {
            if ($tokenDir->isDot() || ! $tokenDir->isDir() || $tokenDir->isLink()) {
                continue;
            }

            if (! preg_match('/^[a-f0-9]{32}$/', $tokenDir->getFilename())) {
                continue;
            }

            $tokenPath = wp_normalize_path($tokenDir->getPathname());
            $public = $tokenPath . '/' . $filename;

            if (is_file($public) || is_link($public)) {
                self::unlinkPublished($public);
            }

            @rmdir($tokenPath);
        }
    }

    public static function removeAll(): void
    {
        self::cleanup(0);

        $root = self::trustedRoot();

        if ($root === null) {
            return;
        }

        @unlink($root . '/.htaccess');
        @unlink($root . '/index.html');
        @rmdir($root);
    }

    public static function prefersInternalRedirect(): bool
    {
        $software = strtolower((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''));

        if (str_contains($software, 'litespeed')) {
            return true;
        }

        return isset($_SERVER['LSAPI_VERSION']) || function_exists('litespeed_request_headers');
    }

    /**
     * URI path safe to pass to X-LiteSpeed-Location. Null when $url is not one of our links.
     */
    public static function internalUri(string $url): ?string
    {
        $path = wp_parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || ! str_starts_with($path, '/')) {
            return null;
        }

        $path = str_replace(["\0", "\r", "\n"], '', $path);

        if (str_contains($path, '..') || str_contains($path, '\\')) {
            return null;
        }

        if (! preg_match('#/badgerbackup-dl/[a-f0-9]{32}/[a-zA-Z0-9][a-zA-Z0-9._-]*$#', $path)) {
            return null;
        }

        return $path;
    }

    private static function publish(string $source, string $dest): bool
    {
        $published = function_exists('link') && @link($source, $dest);

        if (! $published) {
            $size = filesize($source);
            $free = @disk_free_space(dirname($dest));

            if ($size === false || $free === false || $free < ($size + 1048576)) {
                return false;
            }

            set_time_limit(0);
            $published = @copy($source, $dest);
        }

        if (! $published || ! is_file($dest)) {
            if (is_file($dest) || is_link($dest)) {
                self::unlinkPublished($dest);
            }

            return false;
        }

        $sourceSize = filesize($source);
        $destSize = filesize($dest);

        if ($sourceSize === false || $destSize === false || $sourceSize !== $destSize) {
            self::unlinkPublished($dest);

            return false;
        }

        chmod($dest, self::PUBLIC_FILE_MODE);
        clearstatcache(true, $dest);
        clearstatcache(true, $source);

        return true;
    }

    private static function ensureRoot(): ?string
    {
        $root = self::baseDir();

        if ($root === null) {
            return null;
        }

        if (! is_dir($root) && ! wp_mkdir_p($root)) {
            return null;
        }

        if (is_link($root)) {
            return null;
        }

        chmod($root, self::DIR_MODE);
        self::writeGuards($root);

        return self::trustedRoot();
    }

    private static function uploadsBasedir(): ?string
    {
        if (! function_exists('wp_upload_dir')) {
            return null;
        }

        $uploads = wp_upload_dir(false);

        if (! is_array($uploads) || ! empty($uploads['error']) || ! is_string($uploads['basedir'] ?? null)) {
            return null;
        }

        $basedir = untrailingslashit($uploads['basedir']);

        if ($basedir === '') {
            return null;
        }

        return wp_normalize_path($basedir);
    }

    private static function baseDir(): ?string
    {
        $uploads = self::uploadsBasedir();

        if ($uploads === null) {
            return null;
        }

        return $uploads . '/' . self::DIR_NAME;
    }

    /**
     * Real directory under uploads. Refuses a swapped symlink so cleanup cannot
     * walk into the backup directory.
     */
    private static function trustedRoot(): ?string
    {
        $root = self::baseDir();
        $uploads = self::uploadsBasedir();

        if ($root === null || $uploads === null || ! is_dir($root) || is_link($root)) {
            return null;
        }

        $realRoot = realpath($root);
        $realUploads = realpath($uploads);

        if ($realRoot === false || $realUploads === false) {
            return null;
        }

        $realRoot = wp_normalize_path($realRoot);
        $expected = wp_normalize_path($realUploads) . '/' . self::DIR_NAME;

        if ($realRoot !== $expected) {
            return null;
        }

        return $realRoot;
    }

    private static function urlFor(string $absoluteFile): ?string
    {
        if (! defined('ABSPATH')) {
            return null;
        }

        $root = wp_normalize_path(untrailingslashit(ABSPATH));
        $path = wp_normalize_path($absoluteFile);

        if (! str_starts_with($path, $root . '/')) {
            return null;
        }

        return home_url(substr($path, strlen($root)));
    }

    private static function removeTokenDir(string $realRoot, string $dir): void
    {
        if (is_link($dir)) {
            if (wp_normalize_path(dirname($dir)) === $realRoot) {
                @unlink($dir);
            }

            return;
        }

        $realDir = realpath($dir);

        if ($realDir === false) {
            return;
        }

        $realDir = wp_normalize_path($realDir);

        if (! str_starts_with($realDir, $realRoot . '/')) {
            return;
        }

        if (wp_normalize_path(dirname($realDir)) !== $realRoot) {
            return;
        }

        if (! preg_match('/^[a-f0-9]{32}$/', basename($realDir))) {
            return;
        }

        foreach (new \DirectoryIterator($realDir) as $file) {
            if ($file->isDot() || ($file->isDir() && ! $file->isLink())) {
                continue;
            }

            $path = $file->getPathname();

            if (is_link($path) || is_file($path)) {
                self::unlinkPublished($path);
            }
        }

        @rmdir($realDir);
    }

    private static function unlinkPublished(string $path): void
    {
        $root = self::trustedRoot();

        if ($root === null) {
            return;
        }

        $parent = realpath(dirname($path));

        if ($parent === false) {
            return;
        }

        $parent = wp_normalize_path($parent);

        if (wp_normalize_path(dirname($parent)) !== $root) {
            return;
        }

        if (! preg_match('/^[a-f0-9]{32}$/', basename($parent))) {
            return;
        }

        if (is_link($path)) {
            @unlink($path);

            return;
        }

        if (! is_file($path)) {
            return;
        }

        $stat = stat($path);

        if ($stat !== false && (int) $stat['nlink'] <= 2) {
            @chmod($path, self::BACKUP_FILE_MODE);
        }

        @unlink($path);
    }

    private static function writeGuards(string $dir): void
    {
        $htaccess = $dir . '/.htaccess';
        $content = <<<'HTACCESS'
            # BadgerBackup short-lived downloads. PHP is not executed here.
            <IfModule mod_authz_core.c>
                <FilesMatch "(?i)\.(php[0-9]?|phtml|phar)$">
                    Require all denied
                </FilesMatch>
            </IfModule>
            <IfModule !mod_authz_core.c>
                <FilesMatch "(?i)\.(php[0-9]?|phtml|phar)$">
                    Deny from all
                </FilesMatch>
            </IfModule>
            <IfModule mod_mime.c>
                <FilesMatch "(?i)\.(zip|sql|gz)$">
                    ForceType application/octet-stream
                </FilesMatch>
            </IfModule>
            <IfModule mod_headers.c>
                <FilesMatch "(?i)\.(zip|sql|gz)$">
                    Header set Content-Disposition "attachment"
                    Header set X-Content-Type-Options "nosniff"
                    Header set Cache-Control "private, no-store"
                    Header set X-LiteSpeed-Cache-Control "no-cache"
                    Header set X-Robots-Tag "noindex, nofollow"
                </FilesMatch>
            </IfModule>
            HTACCESS;

        if (! is_file($htaccess) || file_get_contents($htaccess) !== $content) {
            file_put_contents($htaccess, $content, LOCK_EX);
            chmod($htaccess, self::PUBLIC_FILE_MODE);
        }

        $index = $dir . '/index.html';

        if (! is_file($index)) {
            file_put_contents($index, '', LOCK_EX);
            chmod($index, self::PUBLIC_FILE_MODE);
        }
    }
}
