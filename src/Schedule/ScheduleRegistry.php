<?php

declare(strict_types=1);

namespace BackupBadger\Schedule;

use BackupBadger\Log\Logger;

final class ScheduleRegistry
{
    private const string OPTION_PREFIX = 'badgerbackup_schedule_';
    private const string CRON_HOOK = 'badgerbackup_schedule_hook';

    /** @var array<string, Schedule>|null */
    private ?array $schedules = null;

    /**
     * @return array<string, Schedule>
     */
    public function all(): array
    {
        if ($this->schedules !== null) {
            return $this->schedules;
        }

        $this->schedules = [];

        $ids = $this->discoverScheduleIds();

        foreach ($ids as $id) {
            $this->schedules[$id] = new Schedule($id);
        }

        return $this->schedules;
    }

    public function get(string $id): ?Schedule
    {
        $all = $this->all();
        return $all[$id] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->all() === [];
    }

    /**
     * Register the WP-Cron callback that dispatches to the correct schedule.
     */
    public function registerCronCallback(): void
    {
        add_action(self::CRON_HOOK, function ($scheduleId): void {
            $scheduleId = (string) $scheduleId;

            Logger::info('cron.dispatch', [
                'hook' => self::CRON_HOOK,
                'schedule_id' => $scheduleId,
            ]);

            $schedule = $this->get($scheduleId);

            if ($schedule === null) {
                Logger::error('cron.schedule_not_found', [
                    'hook' => self::CRON_HOOK,
                    'schedule_id' => $scheduleId,
                ]);
                return;
            }

            $schedule?->run();
        });
    }

    /**
     * Clears the in-memory cache so the next call to all() reloads from DB.
     */
    public function refresh(): void
    {
        $this->schedules = null;
    }

    /**
     * @return list<string>
     */
    private function discoverScheduleIds(): array
    {
        global $wpdb;

        $results = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like(self::OPTION_PREFIX) . '%',
            )
        );

        $ids = [];
        $prefixLength = strlen(self::OPTION_PREFIX);

        foreach ($results as $optionName) {
            $id = substr($optionName, $prefixLength);

            if ($id !== '' && $id !== false) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
