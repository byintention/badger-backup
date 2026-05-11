<?php

declare(strict_types=1);

namespace BackupBadger\Admin;

use BackupBadger\Backup\BackupType;
use BackupBadger\Backup\Excludes;
use BackupBadger\Schedule\Schedule;
use BackupBadger\Storage\Path;

final class NextBackupSummary
{
    private const string TRANSIENT_PREFIX = 'badgerbackup_est_';
    private const int ESTIMATE_TTL = 3600;
    private const int ZIP_MAX_FILE_BYTES = 2_147_483_647;

    public static function clearCacheForSchedule(string $scheduleId): void
    {
        delete_transient(self::TRANSIENT_PREFIX . $scheduleId);
    }

    public static function htmlParagraph(Schedule $schedule): string
    {
        $text = self::plainText($schedule);

        return '<p class="description">' . esc_html($text) . '</p>';
    }

    public static function plainText(Schedule $schedule): string
    {
        $out = '';

        if ($schedule->isRunning()) {
            $out .= 'A backup is running right now. ';
        }

        $nextTs = $schedule->nextRunTime();
        $isAutomatic = $schedule->frequency()->isScheduled();
        $hasScheduledRun = $isAutomatic && $nextTs !== null;

        if ($hasScheduledRun) {
            $when = wp_date('l, F j, Y \a\t g:i A', $nextTs);
            $tz = wp_timezone_string();
            $tzLabel = $tz !== '' ? $tz : 'site timezone';
            $out .= "The next automatic backup is scheduled for {$when} ({$tzLabel}). ";
        } else {
            $out .= 'This schedule does not run automatically. When you start a backup below, ';
        }

        $type = $schedule->type();
        $out .= self::typeSentence($type, $hasScheduledRun);

        $sizeSentence = self::sizeSentence($schedule, $type);
        if ($sizeSentence !== '') {
            $out .= ' ' . $sizeSentence;
        }

        return trim(preg_replace('/\s+/', ' ', $out));
    }

    private static function typeSentence(BackupType $type, bool $capitalizeIt): string
    {
        $body = match ($type) {
            BackupType::Complete => 'it will be a full backup of your site files and the WordPress database.',
            BackupType::File => 'it will back up your site files only (not the database).',
            BackupType::Database => 'it will back up the WordPress database only (not files).',
        };

        if ($capitalizeIt) {
            return ucfirst($body);
        }

        return $body;
    }

    private static function sizeSentence(Schedule $schedule, BackupType $type): string
    {
        $est = self::getEstimates($schedule);
        $chunks = [];

        if ($type->includesFiles()) {
            $files = $est['files'];
            if ($files > 0) {
                $chunks[] = 'About ' . size_format($files) . ' of files on disk would be included (the BadgerBackup backup folder is excluded); the archive is usually smaller than that.';
            } else {
                $chunks[] = 'No readable files were counted for the size estimate, or the site root could not be scanned.';
            }
        }

        if ($type->includesDatabase()) {
            $db = $est['db'];
            if ($db > 0) {
                $chunks[] = 'The database tables are roughly ' . size_format($db) . ' in reported size (the dump file may differ).';
            } else {
                $chunks[] = 'Database size could not be estimated from the server metadata.';
            }
        }

        return implode(' ', $chunks);
    }

    /**
     * @return array{files: int, db: int}
     */
    private static function getEstimates(Schedule $schedule): array
    {
        $key = self::TRANSIENT_PREFIX . $schedule->id();
        $cached = get_transient($key);

        if (is_array($cached)
            && isset($cached['files'], $cached['db'])
            && is_int($cached['files'])
            && is_int($cached['db'])
        ) {
            return ['files' => $cached['files'], 'db' => $cached['db']];
        }

        $type = $schedule->type();
        $files = $type->includesFiles() ? self::estimateFilesBytes($schedule) : 0;
        $db = $type->includesDatabase() ? self::estimateDatabaseBytes() : 0;
        $payload = ['files' => $files, 'db' => $db];
        set_transient($key, $payload, self::ESTIMATE_TTL);

        return $payload;
    }

    private static function estimateFilesBytes(Schedule $schedule): int
    {
        $backupDir = Path::backupDir();
        $backupReal = realpath($backupDir);

        $excludes = Excludes::withDefaults($schedule->excludeRules());
        $iterator = $excludes->filterIterator(Path::root());
        $total = 0;

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) {
                continue;
            }

            if (! $file->isReadable()) {
                continue;
            }

            $path = $file->getPathname();
            $real = realpath($path);

            if ($real !== false && $backupReal !== false) {
                if ($real === $backupReal || str_starts_with($real, $backupReal . DIRECTORY_SEPARATOR)) {
                    continue;
                }
            }

            $size = $file->getSize();

            if ($size > self::ZIP_MAX_FILE_BYTES) {
                continue;
            }

            $total += $size;
        }

        return $total;
    }

    private static function estimateDatabaseBytes(): int
    {
        global $wpdb;

        if (! defined('DB_NAME')) {
            return 0;
        }

        $raw = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s',
                DB_NAME,
            ),
        );

        if ($raw === null || $raw === '') {
            return 0;
        }

        return max(0, (int) $raw);
    }
}
