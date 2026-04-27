<?php

declare(strict_types=1);

namespace BackupBadger\Backup;

use BackupBadger\Backup\Engine\Database\PdoDumpEngine;
use BackupBadger\Backup\Engine\EngineException;
use BackupBadger\Backup\Engine\File\ZipArchiveEngine;
use BackupBadger\Storage\Path;

final class Backup
{
    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $errors = [];

    private ?string $databaseFile = null;
    private ?string $archiveFile = null;

    public function __construct(
        private readonly BackupType $type,
        private readonly Excludes $excludes,
        private readonly Status $status,
        private readonly string $scheduleId,
    ) {}

    /**
     * Run the backup. Returns the path to the final backup file.
     *
     * Files are written to a .tmp path first, then atomically renamed to the
     * final path on completion so that incomplete backups never appear in listings.
     *
     * For Complete backups, the DB dump is included inside the zip archive.
     *
     * @throws EngineException If all engines fail.
     */
    public function run(): string
    {
        $timestamp = wp_date('Y-m-d-His');
        $siteName = preg_replace('/[^a-zA-Z0-9_-]/', '-', parse_url(home_url(), PHP_URL_HOST) ?? 'site');
        $scoped = $siteName . '-' . Path::scheduleFilenameInfix($this->scheduleId) . '-';
        $backupDir = Path::backupDir();

        if (! is_dir($backupDir)) {
            wp_mkdir_p($backupDir);
            Path::protect($backupDir);
        }

        $dbFinal = null;
        $dbTmp = null;
        $zipFinal = null;
        $zipTmp = null;

        try {
            if ($this->type->includesDatabase()) {
                $this->status->update('Backing up database', 0);
                $dbFinal = $backupDir . '/' . $scoped . 'database-' . $timestamp . '.sql';
                $dbTmp = $dbFinal . '.tmp';
                $this->runDatabaseBackup($dbTmp);
            }

            if ($this->type->includesFiles()) {
                $this->status->update('Backing up files', $this->type === BackupType::Complete ? 50 : 0);
                $zipFinal = $backupDir . '/' . $scoped . 'files-' . $timestamp . '.zip';
                $zipTmp = $zipFinal . '.tmp';
                $this->runFileBackup($zipTmp);
            }

            if ($this->type === BackupType::Complete && $dbTmp !== null && $zipTmp !== null) {
                $this->status->update('Combining backups', 90);
                $this->embedDatabaseInArchive($dbTmp, $zipTmp, basename($dbFinal));
                $dbFinal = null;
            }

            if ($zipTmp !== null && file_exists($zipTmp) && $zipFinal !== null) {
                rename($zipTmp, $zipFinal);
                $this->archiveFile = $zipFinal;
                $zipTmp = null;
            }

            if ($dbTmp !== null && file_exists($dbTmp) && $dbFinal !== null) {
                rename($dbTmp, $dbFinal);
                $this->databaseFile = $dbFinal;
                $dbTmp = null;
            }
        } catch (\Throwable $e) {
            if ($dbTmp !== null && file_exists($dbTmp)) {
                @unlink($dbTmp);
            }
            if ($zipTmp !== null && file_exists($zipTmp)) {
                @unlink($zipTmp);
            }
            throw $e;
        }

        $this->status->update('Backup complete', 100);

        return $this->archiveFile ?? $this->databaseFile;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function databaseFile(): ?string
    {
        return $this->databaseFile;
    }

    public function archiveFile(): ?string
    {
        return $this->archiveFile;
    }

    private function runDatabaseBackup(string $outputPath): void
    {
        if (! PdoDumpEngine::isAvailable()) {
            throw new EngineException('PDO MySQL extension is not available. Cannot back up the database.');
        }

        $engine = new PdoDumpEngine();

        try {
            $engine->backup($outputPath);
        } finally {
            $this->warnings = array_merge($this->warnings, $engine->warnings());
            $this->errors = array_merge($this->errors, $engine->errors());
        }
    }

    private function runFileBackup(string $outputPath): void
    {
        if (! ZipArchiveEngine::isAvailable()) {
            throw new EngineException('ZipArchive extension is not available. Cannot back up files.');
        }

        $engine = new ZipArchiveEngine($this->excludes, $this->status);

        try {
            $engine->backup($outputPath);
        } finally {
            $this->warnings = array_merge($this->warnings, $engine->warnings());
            $this->errors = array_merge($this->errors, $engine->errors());
        }
    }

    private function embedDatabaseInArchive(string $sqlPath, string $zipPath, string $entryName): void
    {
        if (! file_exists($sqlPath) || ! file_exists($zipPath)) {
            return;
        }

        $zip = new \ZipArchive();

        if ($zip->open($zipPath) !== true) {
            $this->warnings[] = 'Could not embed database dump in archive';
            return;
        }

        $zip->addFile($sqlPath, $entryName);
        $zip->close();

        unlink($sqlPath);
    }
}
