<?php

declare(strict_types=1);

namespace BackupBadger\Backup\Engine;

interface EngineInterface
{
    /**
     * Run the backup and return the path to the created file.
     *
     * @throws EngineException If the backup fails entirely.
     */
    public function backup(string $outputPath): string;

    /**
     * Verify that the backup file is valid (exists, non-empty, readable).
     */
    public function verify(string $filePath): bool;

    /**
     * Non-fatal warnings collected during the backup.
     *
     * @return list<string>
     */
    public function warnings(): array;

    /**
     * Fatal errors that caused the backup to fail.
     *
     * @return list<string>
     */
    public function errors(): array;

    /**
     * Whether this engine is available on the current system.
     */
    public static function isAvailable(): bool;
}
