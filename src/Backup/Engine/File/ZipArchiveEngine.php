<?php

declare(strict_types=1);

namespace BackupBadger\Backup\Engine\File;

use BackupBadger\Backup\Engine\EngineException;
use BackupBadger\Backup\Engine\EngineInterface;
use BackupBadger\Backup\Excludes;
use BackupBadger\Backup\Status;
use BackupBadger\Log\Logger;
use BackupBadger\Storage\Path;

final class ZipArchiveEngine implements EngineInterface
{
    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly Excludes $excludes,
        private readonly ?Status $status = null,
        private readonly int $estimatedFileCount = 0,
        private readonly int $progressMin = 0,
        private readonly int $progressMax = 100,
    ) {}

    public function backup(string $outputPath): string
    {
        $this->warnings = [];
        $this->errors = [];

        Logger::info('files.zip.start', [
            'output' => basename($outputPath),
        ]);

        // Try to prevent timeouts on shared hosts. If the host disallows this, it will no-op.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $zip = new \ZipArchive();
        $result = $zip->open($outputPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        if ($result !== true) {
            $this->errors[] = "Failed to create zip archive (error code: {$result})";
            throw new EngineException("Failed to create zip archive (error code: {$result})");
        }

        $root = Path::root();
        $rootLength = strlen($root) + 1;
        $fileCount = 0;

        try {
            $iterator = $this->excludes->filterIterator($root);

            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isDir()) {
                    $relativePath = substr($file->getPathname(), $rootLength);
                    if ($relativePath !== false && $relativePath !== '') {
                        $zip->addEmptyDir($relativePath);
                    }
                    continue;
                }

                if (! $file->isReadable()) {
                    $this->warnings[] = 'Skipped unreadable file: ' . substr($file->getPathname(), $rootLength);
                    continue;
                }

                // Skip files larger than 2GB (ZipArchive limitation)
                if ($file->getSize() > 2_147_483_647) {
                    $this->warnings[] = 'Skipped file larger than 2GB: ' . substr($file->getPathname(), $rootLength);
                    continue;
                }

                $relativePath = substr($file->getPathname(), $rootLength);

                if ($relativePath === false || $relativePath === '') {
                    continue;
                }

                if (! $zip->addFile($file->getPathname(), $relativePath)) {
                    $this->warnings[] = 'Failed to add file: ' . $relativePath;
                    continue;
                }

                $fileCount++;

                if ($fileCount % 50 === 0) {
                    if (function_exists('set_time_limit')) {
                        @set_time_limit(30);
                    }
                    $this->reportFileProgress($fileCount);
                }

                // Periodically close and reopen to flush memory on large sites
                if ($fileCount % 500 === 0) {
                    Logger::info('files.zip.flush', ['files' => $fileCount]);
                    $zip->close();
                    $zip = new \ZipArchive();
                    if ($zip->open($outputPath) !== true) {
                        $this->errors[] = 'Failed to reopen zip archive during flush';
                        throw new EngineException('Failed to reopen zip archive during flush');
                    }
                    $this->status?->heartbeat();
                }
            }
        } catch (EngineException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->errors[] = 'File backup failed';
            $zip->close();
            $this->cleanup($outputPath);

            $message = Path::redactBackupDir($e->getMessage());
            error_log('BadgerBackup ZipArchiveEngine error: ' . $message);
            Logger::error('files.zip.error', [
                'output' => basename($outputPath),
                'files' => $fileCount,
                'error' => $message,
                'class' => $e::class,
            ]);

            throw new EngineException('File backup failed', previous: $e);
        }

        $zip->close();

        if ($fileCount === 0) {
            $this->warnings[] = 'No files were added to the archive';
        }

        if (! $this->verify($outputPath)) {
            $this->errors[] = 'Zip archive is invalid or empty';
            $this->cleanup($outputPath);
            Logger::error('files.zip.verify_failed', [
                'output' => basename($outputPath),
                'files' => $fileCount,
            ]);
            throw new EngineException('Zip archive is invalid or empty');
        }

        Logger::info('files.zip.done', [
            'output' => basename($outputPath),
            'files' => $fileCount,
            'bytes' => filesize($outputPath) ?: 0,
        ]);

        return $outputPath;
    }

    public function verify(string $filePath): bool
    {
        if (! file_exists($filePath) || filesize($filePath) === 0) {
            return false;
        }

        $zip = new \ZipArchive();
        $result = $zip->open($filePath, \ZipArchive::RDONLY);

        if ($result !== true) {
            return false;
        }

        $valid = $zip->numFiles > 0;
        $zip->close();

        return $valid;
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public static function isAvailable(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    public static function countFiles(Excludes $excludes): int
    {
        $count = 0;
        $iterator = $excludes->filterIterator(Path::root());

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $count++;
            }
        }

        return $count;
    }

    private function reportFileProgress(int $fileCount): void
    {
        if ($this->status === null) {
            return;
        }

        if ($this->estimatedFileCount > 0) {
            $fraction = min($fileCount / $this->estimatedFileCount, 1.0);
            $pct = $this->progressMin + (int) round($fraction * ($this->progressMax - $this->progressMin));
            $this->status->update('Backing up files', min($pct, $this->progressMax));
        } else {
            $this->status->heartbeat();
        }
    }

    private function cleanup(string $path): void
    {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}
