<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/vendor/autoload.php';

global $wpdb;

// Remove all schedule options
$scheduleOptions = $wpdb->get_col(
    $wpdb->prepare(
        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('badgerbackup_schedule_') . '%',
    )
);

foreach ($scheduleOptions as $option) {
    delete_option($option);
}

// Unschedule all cron events for our hook
if (function_exists('wp_clear_scheduled_hook')) {
    wp_clear_scheduled_hook('badgerbackup_schedule_hook');
}

$crons = _get_cron_array();

if (is_array($crons)) {
    foreach ($crons as $timestamp => $cronEvents) {
        if (! isset($cronEvents['badgerbackup_schedule_hook'])) {
            continue;
        }

        foreach ($cronEvents['badgerbackup_schedule_hook'] as $event) {
            wp_unschedule_event((int) $timestamp, 'badgerbackup_schedule_hook', $event['args'] ?? []);
        }
    }
}

// Remove plugin options
delete_option('badgerbackup_version');
delete_option('badgerbackup_directory_key');
delete_option('badgerbackup_legacy_backupbadger_purged');
delete_option('backupbadger_version');
delete_option('backupbadger_directory_key');

// Remove transients
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_badgerbackup_') . '%',
        $wpdb->esc_like('_transient_timeout_badgerbackup_') . '%',
        $wpdb->esc_like('_site_transient_badgerbackup_') . '%',
        $wpdb->esc_like('_site_transient_timeout_badgerbackup_') . '%',
        $wpdb->esc_like('_transient_backupbadger_') . '%',
        $wpdb->esc_like('_transient_timeout_backupbadger_') . '%',
        $wpdb->esc_like('_site_transient_backupbadger_') . '%',
        $wpdb->esc_like('_site_transient_timeout_backupbadger_') . '%',
    )
);

// Remove backup directory and all files
BackupBadger\Storage\Path::removeBackupDir();
BackupBadger\Storage\DownloadLink::removeAll();
