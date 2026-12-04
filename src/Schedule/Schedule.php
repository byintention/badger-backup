<?php

declare(strict_types=1);

namespace BackupBadger\Schedule;

use BackupBadger\Admin\NextBackupSummary;
use BackupBadger\Backup\Backup;
use BackupBadger\Backup\BackupType;
use BackupBadger\Backup\Excludes;
use BackupBadger\Backup\Status;
use BackupBadger\Storage\DownloadLink;
use BackupBadger\Storage\Path;

final class Schedule
{
    private const string CRON_HOOK = 'badgerbackup_schedule_hook';
    private const string OPTION_PREFIX = 'badgerbackup_schedule_';
    private const string LOCK_PREFIX = 'badgerbackup_running_';
    /** Refreshed on every status update / zip chunk — TTL is a safety cap for stuck locks. */
    private const int LOCK_TTL = 28800; // 8 hours

    private readonly string $optionName;
    private BackupType $type;
    private Frequency $frequency;
    private int $maxBackups;
    private array $excludeRules;
    private string $startTime; // HH:MM in site timezone
    private int $startDay; // 1-7 (Mon-Sun) for weekly/fortnightly, 1-28 for monthly, 0 = not applicable

    public function __construct(
        private readonly string $id,
    ) {
        $this->optionName = self::OPTION_PREFIX . $this->id;
        $this->loadOptions();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function type(): BackupType
    {
        return $this->type;
    }

    public function frequency(): Frequency
    {
        return $this->frequency;
    }

    public function maxBackups(): int
    {
        return $this->maxBackups;
    }

    /** @return list<string> */
    public function excludeRules(): array
    {
        return $this->excludeRules;
    }

    public function startTime(): string
    {
        return $this->startTime;
    }

    public function setType(BackupType $type): void
    {
        $this->type = $type;
        $this->save();
        $this->scheduleCron();
    }

    public function setFrequency(Frequency $frequency): void
    {
        $this->frequency = $frequency;
        $this->save();
        $this->scheduleCron();
    }

    public function setMaxBackups(int $max): void
    {
        $this->maxBackups = max(1, $max);
        $this->save();
    }

    /** @param list<string> $rules */
    public function setExcludeRules(array $rules): void
    {
        $this->excludeRules = $rules;
        $this->save();
    }

    public function setStartTime(string $time): void
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time)) {
            $this->startTime = $time;
            $this->save();
            $this->scheduleCron();
        }
    }

    public function startDay(): int
    {
        return $this->startDay;
    }

    public function setStartDay(int $day): void
    {
        $this->startDay = max(0, min(28, $day));
        $this->save();
        $this->scheduleCron();
    }

    /**
     * Run the backup for this schedule.
     *
     * @return string|null Path to the backup file, or null on failure.
     */
    public function run(): ?string
    {
        if ($this->isLocked()) {
            error_log("BadgerBackup: Schedule {$this->id} is already running, skipping.");
            return null;
        }

        $this->lock();
        $status = new Status($this->id, function (): void {
            $this->refreshLock();
        });

        Path::cleanupTempFiles();
        DownloadLink::cleanup();

        try {
            $excludes = Excludes::withDefaults($this->excludeRules);
            $backup = new Backup($this->type, $excludes, $status, $this->id);
            $result = $backup->run();

            if ($backup->warnings() !== []) {
                foreach ($backup->warnings() as $warning) {
                    error_log("BadgerBackup warning [{$this->id}]: " . Path::redactBackupDir($warning));
                }
            }

            $this->rotateBackups();

            return $result;
        } catch (\Throwable $e) {
            error_log("BadgerBackup error [{$this->id}]: " . Path::redactBackupDir($e->getMessage()));
            return null;
        } finally {
            $status->clear();
            $this->unlock();
        }
    }

    public function scheduleCron(): void
    {
        $this->unscheduleCron();

        if (! $this->frequency->isScheduled()) {
            return;
        }

        $cronSchedule = $this->frequency->cronSchedule();

        if ($cronSchedule === null) {
            return;
        }

        $startTimestamp = $this->calculateNextStart();

        wp_schedule_event($startTimestamp, $cronSchedule['name'], self::CRON_HOOK, [$this->id]);
    }

    /**
     * WP-Cron matches hook arguments by value; older events may have used a numeric ID
     * while options/callbacks use a string (or the reverse). Try both so lookups work.
     *
     * @return list<array{0: string|int}>
     */
    private function cronArgVariants(): array
    {
        $variants = [[$this->id]];

        if ($this->id !== '' && ctype_digit($this->id)) {
            $variants[] = [(int) $this->id];
        }

        return $variants;
    }

    public function unscheduleCron(): void
    {
        foreach ($this->cronArgVariants() as $args) {
            while (($timestamp = wp_next_scheduled(self::CRON_HOOK, $args)) !== false) {
                wp_unschedule_event($timestamp, self::CRON_HOOK, $args);
            }
        }
    }

    public function nextRunTime(): ?int
    {
        foreach ($this->cronArgVariants() as $args) {
            $timestamp = wp_next_scheduled(self::CRON_HOOK, $args);
            if ($timestamp !== false) {
                return (int) $timestamp;
            }
        }

        if (! $this->frequency->isScheduled()) {
            return null;
        }

        $this->scheduleCron();
        $timestamp = wp_next_scheduled(self::CRON_HOOK, [$this->id]);

        return $timestamp !== false ? (int) $timestamp : null;
    }

    public function status(): ?array
    {
        return (new Status($this->id))->read();
    }

    public function isRunning(): bool
    {
        $status = new Status($this->id);
        return ! $status->isStale() && $status->read() !== null;
    }

    public function save(): void
    {
        $data = [
            'type'         => $this->type->value,
            'reoccurrence' => $this->frequency->value,
            'max_backups'  => $this->maxBackups,
            'excludes'     => $this->excludeRules,
            'start_time'   => $this->startTime,
            'start_day'    => $this->startDay,
        ];

        update_option($this->optionName, $data, autoload: false);

        NextBackupSummary::clearCacheForSchedule($this->id);
    }

    public function delete(): void
    {
        $this->unscheduleCron();
        delete_option($this->optionName);
    }

    /**
     * Create a new schedule with the given settings.
     */
    public static function create(
        BackupType $type,
        Frequency $frequency,
        int $maxBackups = 3,
        array $excludeRules = [],
        string $startTime = '00:00',
        int $startDay = 0,
    ): self {
        $id = (string) time();

        $schedule = new self($id);
        $schedule->type = $type;
        $schedule->frequency = $frequency;
        $schedule->maxBackups = max(1, $maxBackups);
        $schedule->excludeRules = $excludeRules;
        $schedule->startTime = $startTime;
        $schedule->startDay = max(0, min(28, $startDay));
        $schedule->save();
        $schedule->scheduleCron();

        return $schedule;
    }

    public function isLocked(): bool
    {
        $lock = get_transient(self::LOCK_PREFIX . $this->id);

        if ($lock === false) {
            return false;
        }

        // Auto-recover from stale locks: if the status file shows the
        // process is gone, clear the lock so a new backup can start.
        $status = new Status($this->id);
        if ($status->isStale()) {
            $this->unlock();
            $status->clear();
            return false;
        }

        return true;
    }

    /**
     * @return list<\SplFileInfo> Backups for this schedule, newest first.
     */
    public function backups(): array
    {
        return Path::listBackupsForSchedule($this->id);
    }

    public function title(): string
    {
        return $this->type->label();
    }

    private function lock(): void
    {
        set_transient(self::LOCK_PREFIX . $this->id, time(), self::LOCK_TTL);
    }

    private function unlock(): void
    {
        delete_transient(self::LOCK_PREFIX . $this->id);
    }

    private function refreshLock(): void
    {
        set_transient(self::LOCK_PREFIX . $this->id, time(), self::LOCK_TTL);
    }

    private function rotateBackups(): void
    {
        if ($this->maxBackups <= 0) {
            return;
        }

        $backups = Path::listBackupsForSchedule($this->id);

        if (count($backups) <= $this->maxBackups) {
            return;
        }

        $toDelete = array_slice($backups, $this->maxBackups);

        foreach ($toDelete as $file) {
            Path::secureDelete($file->getPathname());
        }
    }

    private function loadOptions(): void
    {
        $options = get_option($this->optionName, []);

        if (! is_array($options)) {
            $options = [];
        }

        $this->type = BackupType::tryFrom($options['type'] ?? '') ?? BackupType::Complete;
        $this->frequency = Frequency::tryFrom($options['reoccurrence'] ?? '') ?? Frequency::Weekly;
        $this->maxBackups = max(1, (int) ($options['max_backups'] ?? 3));

        $excludes = $options['excludes'] ?? [];
        $this->excludeRules = is_array($excludes) ? array_values(array_filter($excludes, 'is_string')) : [];

        $time = $options['start_time'] ?? '00:00';
        $this->startTime = is_string($time) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time) ? $time : '00:00';

        $this->startDay = max(0, min(28, (int) ($options['start_day'] ?? 0)));
    }

    /**
     * Calculate the next occurrence of the configured start day + time.
     * Returns a UTC timestamp in the site's timezone.
     *
     * - Weekly/Fortnightly: startDay is 1 (Mon) – 7 (Sun), targets that weekday.
     * - Monthly: startDay is 1–28, targets that day of month.
     * - Daily or shorter: startDay is ignored, next occurrence of HH:MM.
     */
    private function calculateNextStart(): int
    {
        $tz = wp_timezone();
        [$hour, $minute] = array_map('intval', explode(':', $this->startTime));

        $now = new \DateTimeImmutable('now', $tz);

        if ($this->startDay > 0 && $this->frequency === Frequency::Monthly) {
            $candidate = $now->setDate(
                (int) $now->format('Y'),
                (int) $now->format('n'),
                min($this->startDay, (int) $now->format('t')),
            )->setTime($hour, $minute, 0);

            if ($candidate <= $now) {
                $nextMonth = $now->modify('first day of next month');
                $candidate = $nextMonth->setDate(
                    (int) $nextMonth->format('Y'),
                    (int) $nextMonth->format('n'),
                    min($this->startDay, (int) $nextMonth->format('t')),
                )->setTime($hour, $minute, 0);
            }

            return $candidate->getTimestamp();
        }

        if ($this->startDay >= 1 && $this->startDay <= 7
            && in_array($this->frequency, [Frequency::Weekly, Frequency::Fortnightly], true)
        ) {
            $dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
            $targetDay = $dayNames[$this->startDay];
            $currentDow = (int) $now->format('N'); // 1=Mon, 7=Sun

            $candidate = $now->setTime($hour, $minute, 0);

            if ($currentDow === $this->startDay) {
                if ($candidate <= $now) {
                    $candidate = $candidate->modify('+7 days');
                }
            } else {
                $candidate = $candidate->modify("next {$targetDay}")->setTime($hour, $minute, 0);
            }

            return $candidate->getTimestamp();
        }

        // Daily, twice-daily, hourly: just the next occurrence of HH:MM
        $candidate = $now->setTime($hour, $minute, 0);

        if ($candidate <= $now) {
            $candidate = $candidate->modify('+1 day');
        }

        return $candidate->getTimestamp();
    }
}
