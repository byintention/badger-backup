<?php

declare(strict_types=1);

namespace BackupBadger\Integration\MainWP;

use BackupBadger\Schedule\ScheduleRegistry;

/**
 * MainWP Child integration: responds to signed Dashboard requests via
 * {@see https://github.com/mainwp/mainwp-child/blob/main/class/class-mainwp-child-callable.php mainwp_child_extra_execution}.
 *
 * The dashboard companion must call {@see MainWPHook::REQUEST_ACTION} by passing
 * {@code action} in the POST body when invoking {@code function=extra_execution}.
 *
 * Response is merged under {@see MainWPHook::RESPONSE_KEY} on the array written by MainWP Child.
 */
final class MainWPHook
{
    public const string REQUEST_ACTION = 'badgerbackup_status';

    /** Top-level key on the Child → Dashboard payload (avoids collisions with other extensions). */
    public const string RESPONSE_KEY = 'badgerbackup';

    public const int SCHEMA_VERSION = 1;

    private const int RECENT_BACKUP_LIMIT = 5;

    public static function register(): void
    {
        add_filter('mainwp_child_extra_execution', [self::class, 'filterExtraExecution'], 10, 2);
    }

    /**
     * @param array<string, mixed> $information
     * @param mixed                $post        Raw {@code $_POST} from MainWP Child (signed request).
     * @return array<string, mixed>
     */
    public static function filterExtraExecution(array $information, $post): array
    {
        if (! is_array($post)) {
            return $information;
        }

        $rawAction = $post['action'] ?? null;

        if (! is_string($rawAction)) {
            return $information;
        }

        $action = sanitize_text_field(wp_unslash($rawAction));

        if ($action !== self::REQUEST_ACTION) {
            return $information;
        }

        if (! defined('BADGERBACKUP_VERSION')) {
            return $information;
        }

        $information[self::RESPONSE_KEY] = self::buildPayload();

        return $information;
    }

    /**
     * @return array{
     *     schema_version: int,
     *     plugin_version: string,
     *     schedules: list<array<string, mixed>>
     * }
     */
    private static function buildPayload(): array
    {
        $registry = new ScheduleRegistry();
        $schedules = [];

        foreach ($registry->all() as $schedule) {
            $backups = $schedule->backups();
            $recent = [];
            $latestAt = null;

            foreach (array_slice($backups, 0, self::RECENT_BACKUP_LIMIT) as $file) {
                $mtime = $file->getMTime();
                $recent[] = [
                    'file'     => $file->getFilename(),
                    'size'     => $file->getSize(),
                    'modified' => $mtime,
                ];

                if ($latestAt === null || $mtime > $latestAt) {
                    $latestAt = $mtime;
                }
            }

            $runStatus = null;

            if ($schedule->isRunning()) {
                $st = $schedule->status();
                if (is_array($st)) {
                    $runStatus = [
                        'action'   => isset($st['action']) && is_string($st['action']) ? $st['action'] : '',
                        'progress' => isset($st['progress']) ? (int) $st['progress'] : 0,
                    ];
                }
            }

            $schedules[] = [
                'id'               => $schedule->id(),
                'title'            => $schedule->title(),
                'type'             => $schedule->type()->value,
                'frequency'        => $schedule->frequency()->value,
                'frequency_label'  => $schedule->frequency()->label(),
                'max_backups'      => $schedule->maxBackups(),
                'start_time'       => $schedule->startTime(),
                'start_day'        => $schedule->startDay(),
                'next_run_ts'      => $schedule->nextRunTime(),
                'is_running'       => $schedule->isRunning(),
                'run_status'       => $runStatus,
                'latest_backup_at' => $latestAt,
                'recent_backups'   => $recent,
            ];
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'plugin_version' => (string) BADGERBACKUP_VERSION,
            'schedules'      => $schedules,
        ];
    }
}
