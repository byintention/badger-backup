<?php

declare(strict_types=1);

namespace BackupBadger;

final class Plugin
{
    private static ?self $instance = null;

    private const string LEGACY_PURGE_FLAG = 'badgerbackup_legacy_backupbadger_purged';

    private function __construct() {}

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function boot(): void
    {
        $this->purgeLegacyBackupBadgerArtifacts();
        $this->upgrade();

        add_action('init', $this->registerCronSchedules(...));

        $registry = new Schedule\ScheduleRegistry();
        $registry->registerCronCallback();

        Integration\MainWP\MainWPHook::register();

        if (is_admin()) {
            add_action('plugins_loaded', $this->loadAdmin(...));
        }
    }

    public static function activate(): void
    {
        $path = Storage\Path::backupDir();

        if (! is_dir($path)) {
            wp_mkdir_p($path);
        }

        Storage\Path::protect($path);

        update_option('badgerbackup_version', BADGERBACKUP_VERSION);
    }

    public static function deactivate(): void
    {
        $registry = new Schedule\ScheduleRegistry();

        foreach ($registry->all() as $schedule) {
            $schedule->unscheduleCron();
        }
    }

    /**
     * One-time migration from BackupBadger-era slugs: options, backup folder, cron, transients.
     */
    private function purgeLegacyBackupBadgerArtifacts(): void
    {
        if (get_option(self::LEGACY_PURGE_FLAG, '') === '1') {
            return;
        }

        global $wpdb;

        $legacyKey = get_option('backupbadger_directory_key', '');
        $currentKey = get_option('badgerbackup_directory_key', '');

        if (is_string($legacyKey) && strlen($legacyKey) === Storage\Path::secretKeyLength()) {
            if ($currentKey === '' || ! is_string($currentKey)) {
                update_option('badgerbackup_directory_key', $legacyKey, true);
            }
            delete_option('backupbadger_directory_key');
            $key = $legacyKey;
        } elseif (is_string($currentKey) && strlen($currentKey) === Storage\Path::secretKeyLength()) {
            $key = $currentKey;
        } else {
            $key = '';
        }

        if ($key !== '') {
            $content = trailingslashit(WP_CONTENT_DIR);
            $oldDir = $content . 'backupbadger-' . $key;
            $newDir = $content . 'badgerbackup-' . $key;

            if (is_dir($oldDir) && ! is_dir($newDir)) {
                @rename($oldDir, $newDir);
            }
        }

        Storage\Path::reset();

        $legacyPrefix = 'backupbadger_schedule_';
        $legacySchedules = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($legacyPrefix) . '%',
            )
        );

        $prefixLen = strlen($legacyPrefix);

        foreach ($legacySchedules as $optionName) {
            $id = substr($optionName, $prefixLen);

            if ($id === '' || $id === false) {
                delete_option($optionName);
                continue;
            }

            $data = get_option($optionName, null);

            if (! is_array($data)) {
                delete_option($optionName);
                continue;
            }

            if (isset($data['reoccurrence']) && is_string($data['reoccurrence'])) {
                $data['reoccurrence'] = str_replace('backupbadger_', 'badgerbackup_', $data['reoccurrence']);
            }

            update_option('badgerbackup_schedule_' . $id, $data, false);
            delete_option($optionName);
        }

        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook('backupbadger_schedule_hook');
        }

        $likeTransient = $wpdb->esc_like('_transient_backupbadger_') . '%';
        $likeTransientTimeout = $wpdb->esc_like('_transient_timeout_backupbadger_') . '%';
        $likeSiteTransient = $wpdb->esc_like('_site_transient_backupbadger_') . '%';
        $likeSiteTransientTimeout = $wpdb->esc_like('_site_transient_timeout_backupbadger_') . '%';

        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
                $likeTransient,
                $likeTransientTimeout,
                $likeSiteTransient,
                $likeSiteTransientTimeout,
            )
        );

        delete_option('backupbadger_version');
        delete_option('backupbadger_directory_key');

        $newPrefix = 'badgerbackup_schedule_';
        $newPrefixLen = strlen($newPrefix);
        $allScheduleOptions = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($newPrefix) . '%',
            )
        );

        foreach ($allScheduleOptions as $optionName) {
            $id = substr($optionName, $newPrefixLen);

            if ($id === '' || $id === false) {
                continue;
            }

            $data = get_option($optionName, null);

            if (! is_array($data)) {
                continue;
            }

            if (isset($data['reoccurrence']) && is_string($data['reoccurrence']) && str_contains($data['reoccurrence'], 'backupbadger_')) {
                $data['reoccurrence'] = str_replace('backupbadger_', 'badgerbackup_', $data['reoccurrence']);
                update_option($optionName, $data, false);
            }

            $schedule = new Schedule\Schedule($id);
            $schedule->scheduleCron();
        }

        update_option(self::LEGACY_PURGE_FLAG, '1', false);
    }

    private function registerCronSchedules(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            foreach (Schedule\Frequency::cases() as $frequency) {
                $cron = $frequency->cronSchedule();
                if ($cron !== null && ! isset($schedules[$cron['name']])) {
                    $schedules[$cron['name']] = $cron;
                }
            }

            return $schedules;
        });
    }

    private function loadAdmin(): void
    {
        (new Admin\AdminPage())->register();
        (new Admin\Actions())->register();
    }

    private function upgrade(): void
    {
        $legacy = get_option('backupbadger_version', false);
        if ($legacy !== false && get_option('badgerbackup_version', false) === false) {
            update_option('badgerbackup_version', is_string($legacy) ? $legacy : '0');
            delete_option('backupbadger_version');
        }

        $installed = get_option('badgerbackup_version', '0');

        if (version_compare($installed, BADGERBACKUP_VERSION, '>=')) {
            return;
        }

        update_option('badgerbackup_version', BADGERBACKUP_VERSION);
    }
}
