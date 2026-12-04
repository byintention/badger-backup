<?php

declare(strict_types=1);

use BackupBadger\Storage\DownloadLink;
use BackupBadger\Storage\Path;

final class DownloadLinkTest extends WP_UnitTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        DownloadLink::removeAll();

        foreach ($this->files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_issue_publishes_a_hardlink_and_cleanup_restores_the_backup(): void
    {
        $backup = $this->makeBackup('demo-bbschedtest-files-20261204.zip');
        $url = DownloadLink::issue($backup);

        $this->assertIsString($url);
        $this->assertNotNull(DownloadLink::internalUri($url));

        $public = $this->publicPath($url);
        $this->assertFileExists($public);
        $this->assertSame(fileinode($backup), fileinode($public));
        $this->assertSame(0644, fileperms($public) & 0777);
        $this->assertSame('zip-bytes', file_get_contents($backup));

        $tokenDir = dirname($public);
        touch($tokenDir, time() - 8000);
        clearstatcache();

        DownloadLink::cleanup();

        $this->assertFileDoesNotExist($public);
        $this->assertFileExists($backup);
        $this->assertSame('zip-bytes', file_get_contents($backup));
        $this->assertSame(0640, fileperms($backup) & 0777);
    }

    public function test_revoke_removes_every_public_name_and_leaves_the_backup(): void
    {
        $backup = $this->makeBackup('demo-bbschedtest-files-20261205.zip');

        $first = DownloadLink::issue($backup);
        $second = DownloadLink::issue($backup);

        $this->assertIsString($first);
        $this->assertIsString($second);
        $this->assertFileExists($this->publicPath($first));
        $this->assertFileExists($this->publicPath($second));

        DownloadLink::revoke($backup);

        $this->assertFileDoesNotExist($this->publicPath($first));
        $this->assertFileDoesNotExist($this->publicPath($second));
        $this->assertFileExists($backup);
        $this->assertSame('zip-bytes', file_get_contents($backup));
        $this->assertSame(0640, fileperms($backup) & 0777);
    }

    public function test_secure_delete_removes_the_public_link_with_the_backup(): void
    {
        $backup = $this->makeBackup('demo-bbschedtest-files-20261206.zip');
        $url = DownloadLink::issue($backup);
        $this->assertIsString($url);
        $public = $this->publicPath($url);

        $this->assertTrue(Path::secureDelete($backup));
        $this->assertFileDoesNotExist($backup);
        $this->assertFileDoesNotExist($public);
    }

    public function test_issue_rejects_files_outside_the_backup_directory(): void
    {
        $outside = sys_get_temp_dir() . '/badgerbackup-not-a-backup-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($outside, 'nope');
        $this->files[] = $outside;

        $this->assertNull(DownloadLink::issue($outside));
        $this->assertNull(DownloadLink::internalUri('https://example.com/wp-config.php'));
        $this->assertNull(DownloadLink::internalUri(
            'https://example.com/wp-content/uploads/badgerbackup-dl/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/../../wp-config.php'
        ));
    }

    private function makeBackup(string $filename): string
    {
        $dir = Path::backupDir();

        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }

        $path = $dir . '/' . $filename;
        file_put_contents($path, 'zip-bytes');
        chmod($path, 0640);
        $this->files[] = $path;

        $real = realpath($path);
        $this->assertNotFalse($real);

        return $real;
    }

    private function publicPath(string $url): string
    {
        $this->assertSame(1, preg_match('#/badgerbackup-dl/([a-f0-9]{32})/([^/]+)$#', $url, $matches));
        $uploads = wp_upload_dir(false);
        $this->assertIsArray($uploads);

        return $uploads['basedir'] . '/badgerbackup-dl/' . $matches[1] . '/' . $matches[2];
    }
}
