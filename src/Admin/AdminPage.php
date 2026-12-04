<?php

declare(strict_types=1);

namespace BackupBadger\Admin;

use BackupBadger\Requirements;
use BackupBadger\Schedule\ScheduleRegistry;
use BackupBadger\Storage\DownloadLink;
use BackupBadger\Storage\Path;

final class AdminPage
{
    private const string CAPABILITY = 'manage_options';
    private const string MENU_SLUG = 'badgerbackup';
    private const string PAGE_TITLE = 'BadgerBackup';

    public function register(): void
    {
        add_action('admin_menu', $this->addMenuPage(...));
    }

    private function addMenuPage(): void
    {
        $hookSuffix = add_management_page(
            self::PAGE_TITLE,
            self::PAGE_TITLE,
            self::CAPABILITY,
            self::MENU_SLUG,
            $this->renderPage(...),
        );

        if ($hookSuffix !== false) {
            add_action("load-{$hookSuffix}", $this->enqueueAssets(...));
        }
    }

    private function enqueueAssets(): void
    {
        $version = BADGERBACKUP_VERSION;
        $assetsUrl = plugins_url('assets/', BADGERBACKUP_FILE);

        wp_enqueue_style('media-views');

        wp_enqueue_style(
            'badgerbackup-admin',
            $assetsUrl . 'badgerbackup.css',
            ['media-views'],
            $version,
        );

        wp_enqueue_script(
            'badgerbackup-admin',
            $assetsUrl . 'badgerbackup.js',
            ['jquery', 'heartbeat'],
            $version,
            true,
        );

        $registry = new ScheduleRegistry();
        $schedules = $registry->all();
        $anyRunning = false;
        foreach ($schedules as $schedule) {
            if ($schedule->isRunning()) {
                $anyRunning = true;
                break;
            }
        }

        $tab = sanitize_text_field($_GET['tab'] ?? '');
        if ($tab !== 'new' && ($tab === '' || ! isset($schedules[$tab]))) {
            $tab = $schedules !== [] ? (string) array_key_first($schedules) : 'new';
        }

        wp_localize_script('badgerbackup-admin', 'BadgerBackup', [
            'ajaxUrl'    => admin_url('admin-ajax.php'),
            'nonce'      => wp_create_nonce('badgerbackup_ajax'),
            'runNonce'   => wp_create_nonce('badgerbackup_run_async'),
            'running'    => 'Backup running…',
            'complete'   => 'Backup complete.',
            'error'      => 'Backup failed.',
            'anyRunning' => $anyRunning,
            'activeTab'  => $tab,
        ]);
    }

    private function renderPage(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to access this page.');
        }

        DownloadLink::cleanup();

        $registry = new ScheduleRegistry();
        $schedules = $registry->all();
        $diagnostics = Requirements::getDiagnostics();
        $legacyBackups = Path::listUnscopedBackups();

        $tab = sanitize_text_field($_GET['tab'] ?? '');
        if ($tab !== 'new' && ($tab === '' || ! isset($schedules[$tab]))) {
            $tab = $schedules !== [] ? (string) array_key_first($schedules) : 'new';
        }
        $activeTab = $tab;

        require __DIR__ . '/views/page.php';
    }
}
