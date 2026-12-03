<?php

declare(strict_types=1);

namespace BackupBadger\Log;

final class Logger
{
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

        $tsLocal = function_exists('wp_date') ? wp_date('c') : gmdate('c');
        $tsUtc = gmdate('c');

        $line = [
            'ts'     => $tsLocal,
            'ts_utc' => $tsUtc,
            'level'  => $level,
            'pid'    => function_exists('getmypid') ? (getmypid() ?: null) : null,
            'msg'    => $message,
            'ctx'    => $context,
        ];

        $json = wp_json_encode($line);
        if ($json === false) {
            return;
        }

        error_log('BadgerBackup ' . $json);
    }
}
