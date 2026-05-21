<?php

declare(strict_types=1);

namespace BackupBadger\Integration\SimpleHistory;

/**
 * Logs backup downloads to Simple History for WP CareHub and audit trails.
 *
 * CareHub's get_backups() matches rows where message LIKE '%backup%'.
 */
final class SimpleHistoryLog
{
    private const string MESSAGE = 'User downloaded backup file {backup_filename}';

    public static function logBackupDownload(string $filename, ?string $realPath = null): void
    {
        $basename = basename($filename);

        $context = [
            'action_type'      => 'Backup downloaded',
            'backup_filename'  => $basename,
        ];

        $userId = (int) get_current_user_id();

        if ($userId > 0) {
            $context['user_id'] = $userId;
        }

        if ($realPath !== null && is_readable($realPath)) {
            $size = filesize($realPath);

            if ($size !== false) {
                $context['backup_size'] = (string) $size;
            }

            $lowerPath = strtolower($realPath);
            $context['backup_type'] = str_ends_with($lowerPath, '.sql.gz') || str_ends_with($lowerPath, '.sql')
                ? 'database'
                : 'files';
        }

        /**
         * @see https://simple-history.com/docs/logging-api/
         * @see WP_CareHub_Dashboard::get_backups() — message must contain "backup"
         */
        do_action('simple_history_log', self::MESSAGE, $context);
    }
}
