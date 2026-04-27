<?php

declare(strict_types=1);

namespace BackupBadger\Schedule;

enum Frequency: string
{
    case Hourly      = 'badgerbackup_hourly';
    case TwiceDaily  = 'badgerbackup_twicedaily';
    case Daily       = 'badgerbackup_daily';
    case Weekly      = 'badgerbackup_weekly';
    case Fortnightly = 'badgerbackup_fortnightly';
    case Monthly     = 'badgerbackup_monthly';
    case Manual      = 'manually';

    public function label(): string
    {
        return match ($this) {
            self::Hourly      => 'Once Hourly',
            self::TwiceDaily  => 'Twice Daily',
            self::Daily       => 'Once Daily',
            self::Weekly      => 'Once Weekly',
            self::Fortnightly => 'Once Fortnightly',
            self::Monthly     => 'Once Monthly',
            self::Manual      => 'Manual Only',
        };
    }

    public function interval(): ?int
    {
        return match ($this) {
            self::Hourly      => 3600,
            self::TwiceDaily  => 43200,
            self::Daily       => 86400,
            self::Weekly      => 604800,
            self::Fortnightly => 1209600,
            self::Monthly     => 2592000,
            self::Manual      => null,
        };
    }

    /**
     * Returns the WP-Cron schedule definition, or null for manual-only.
     *
     * @return array{name: string, interval: int, display: string}|null
     */
    public function cronSchedule(): ?array
    {
        $interval = $this->interval();

        if ($interval === null) {
            return null;
        }

        return [
            'name'     => $this->value,
            'interval' => $interval,
            'display'  => $this->label(),
        ];
    }

    public function isScheduled(): bool
    {
        return $this !== self::Manual;
    }
}
