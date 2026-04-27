<?php

declare(strict_types=1);

namespace BackupBadger\Backup;

enum BackupType: string
{
    case Complete = 'complete';
    case Database = 'database';
    case File     = 'file';

    public function label(): string
    {
        return match ($this) {
            self::Complete => 'Files and Database',
            self::Database => 'Database Only',
            self::File     => 'Files Only',
        };
    }

    public function includesDatabase(): bool
    {
        return $this === self::Complete || $this === self::Database;
    }

    public function includesFiles(): bool
    {
        return $this === self::Complete || $this === self::File;
    }
}
