<?php

declare(strict_types=1);

namespace BackupBadger\Log;

use BackupBadger\Storage\Path;

final class Logger
{
    private const string LOG_FILENAME = 'badgerbackup-debug.log';

    public static function enabled(): bool
    {
        return defined('\\BADGERBACKUP_DEBUG') && (bool) constant('\\BADGERBACKUP_DEBUG');
    }

    /**
     * @param array<string, scalar|null> $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private static function write(string $level, string $message, array $context): void
    {
        if (! self::enabled()) {
            return;
        }

        $dir = Path::backupDir();

        if (! is_dir($dir)) {
            @wp_mkdir_p($dir);
            Path::protect($dir);
        }

        $tsLocal = function_exists('wp_date') ? wp_date('c') : gmdate('c');
        $tsUtc = gmdate('c');

        $line = [
            'ts'     => $tsLocal,
            'ts_utc' => $tsUtc,
            'level' => $level,
            'pid'   => function_exists('getmypid') ? (getmypid() ?: null) : null,
            'msg'   => $message,
            'ctx'   => $context,
        ];

        $json = wp_json_encode($line);
        if ($json === false) {
            return;
        }

        // Append JSON-lines. LOCK_EX reduces interleaving across concurrent runs.
        @file_put_contents($dir . '/' . self::LOG_FILENAME, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

