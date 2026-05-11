<?php

declare(strict_types=1);

use BackupBadger\Admin\NextBackupSummary;

defined('ABSPATH') || exit;

/** @var array<string, \BackupBadger\Schedule\Schedule> $schedules */
/** @var array<string, mixed> $diagnostics */
/** @var list<\SplFileInfo> $legacyBackups */
/** @var string $activeTab */
?>

<div class="wrap">
    <h1>BadgerBackup</h1>

    <?php if (isset($_GET['badgerbackup_message'])): ?>
        <div class="notice notice-success is-dismissible">
            <p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['badgerbackup_message']))); ?></p>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['badgerbackup_error'])): ?>
        <div class="notice notice-error is-dismissible">
            <p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['badgerbackup_error']))); ?></p>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['badgerbackup_notice'])): ?>
        <div class="notice notice-warning is-dismissible">
            <p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['badgerbackup_notice']))); ?></p>
        </div>
    <?php endif; ?>

    <?php if (! empty($diagnostics['warnings'])): ?>
        <div class="notice notice-warning">
            <p><strong>System Notices:</strong></p>
            <ul>
                <?php foreach ($diagnostics['warnings'] as $warning): ?>
                    <li><?php echo esc_html($warning); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($schedules === []): ?>
        <p>No backup schedules configured yet.</p>
    <?php endif; ?>

    <div class="tabs badgerbackup-tabs">
        <ul class="tabList" role="tablist" aria-label="BadgerBackup schedules">
            <?php $tabIndex = 0; ?>
            <?php foreach ($schedules as $id => $schedule): ?>
                <?php
                $tabIndex++;
                $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);
                $isActive = ($activeTab === $id);
                $tabLinkId = 'tabLink' . $tabIndex;
                $tabId = 'tab-' . $safeId;
                $panelId = 'panel-' . $safeId;
                ?>
                <li id="<?php echo esc_attr($tabLinkId); ?>"
                    class="<?php echo $isActive ? 'active' : ''; ?>"
                    aria-selected="<?php echo $isActive ? 'true' : 'false'; ?>">
                    <button role="tab"
                            id="<?php echo esc_attr($tabId); ?>"
                            data-id="<?php echo esc_attr($safeId); ?>"
                            data-tab="<?php echo esc_attr($id); ?>"
                            aria-selected="<?php echo $isActive ? 'true' : 'false'; ?>"
                            aria-controls="<?php echo esc_attr($panelId); ?>"
                            type="button">
                        <?php echo esc_html($schedule->title()); ?>
                    </button>
                </li>
            <?php endforeach; ?>

            <?php $newActive = ($activeTab === 'new'); ?>
            <li id="tabLink-new" class="<?php echo $newActive ? 'active' : ''; ?>" aria-selected="<?php echo $newActive ? 'true' : 'false'; ?>">
                <button role="tab"
                        id="tab-new"
                        data-id="new"
                        data-tab="new"
                        aria-selected="<?php echo $newActive ? 'true' : 'false'; ?>"
                        aria-controls="panel-new"
                        type="button">
                    + Add Schedule
                </button>
            </li>
        </ul>

        <div class="tabsPanel">
            <?php foreach ($schedules as $id => $schedule): ?>
                <?php
                $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $id);
                $isActive = ($activeTab === $id);
                $tabId = 'tab-' . $safeId;
                $panelId = 'panel-' . $safeId;
                ?>
                <div id="<?php echo esc_attr($panelId); ?>"
                     class="tabContent <?php echo $isActive ? 'active' : ''; ?>"
                     role="tabpanel"
                     aria-labelledby="<?php echo esc_attr($tabId); ?>"
                     data-schedule-id="<?php echo esc_attr($id); ?>">

                    <div class="badgerbackup-status" data-schedule-id="<?php echo esc_attr($id); ?>">
                        <?php if ($schedule->isRunning()): ?>
                            <p><span class="spinner is-active" style="float:none;"></span> Backup in progress…</p>
                        <?php endif; ?>
                    </div>

                    <?php echo NextBackupSummary::htmlParagraph($schedule); ?>

                    <div class="badgerbackup-toolbar">
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                            <input type="hidden" name="action" value="badgerbackup_run">
                            <input type="hidden" name="schedule_id" value="<?php echo esc_attr($id); ?>">
                            <?php wp_nonce_field('badgerbackup_run_schedule', 'badgerbackup_nonce'); ?>
                            <button type="submit" class="button button-primary badgerbackup-run-btn"
                                    <?php disabled($schedule->isRunning()); ?>>
                                Run Now
                            </button>
                        </form>

                        <?php if ($schedule->isRunning()): ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                                <input type="hidden" name="action" value="badgerbackup_cancel">
                                <input type="hidden" name="schedule_id" value="<?php echo esc_attr($id); ?>">
                                <?php wp_nonce_field('badgerbackup_cancel_schedule', 'badgerbackup_nonce'); ?>
                                <button type="submit" class="button">Cancel</button>
                            </form>
                        <?php endif; ?>

                        <button type="button" class="button badgerbackup-toggle-settings">Settings</button>

                        <a href="#"
                           class="badgerbackup-delete-schedule submitdelete"
                           data-schedule-id="<?php echo esc_attr($id); ?>">Delete Schedule</a>
                    </div>

                    <?php
                    $backups = $schedule->backups();
                    $backupType = $schedule->type();
                    echo '<div class="badgerbackup-backups" data-schedule-id="' . esc_attr($id) . '">';
                    require __DIR__ . '/backups-table.php';
                    echo '</div>';
                    ?>

                    <div class="badgerbackup-settings" style="display:none;">
                        <h3>Schedule Settings</h3>
                        <?php require __DIR__ . '/schedule-form.php'; ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <div id="panel-new"
                 class="tabContent <?php echo $activeTab === 'new' ? 'active' : ''; ?>"
                 role="tabpanel"
                 aria-labelledby="tab-new">
                <h3>New Schedule</h3>
                <?php
                $id = '';
                $schedule = null;
                require __DIR__ . '/schedule-form.php';
                ?>
            </div>
        </div>
    </div>

    <?php if ($legacyBackups !== []): ?>
        <hr>
        <h2>Older backups (no schedule tag)</h2>
        <p class="description">
            These files were created before per-schedule naming. They are not removed automatically when you rotate backups on a schedule.
            You can download or delete them here.
        </p>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th>File</th>
                    <th>Size</th>
                    <th>Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($legacyBackups as $backup): ?>
                    <tr>
                        <td><?php echo esc_html($backup->getFilename()); ?></td>
                        <td><?php echo esc_html(size_format($backup->getSize())); ?></td>
                        <td><?php echo esc_html(wp_date('M j, Y g:i A', $backup->getMTime())); ?></td>
                        <td>
                            <a href="<?php echo esc_url(wp_nonce_url(
                                add_query_arg([
                                    'action' => 'badgerbackup_download',
                                    'file'   => $backup->getFilename(),
                                ], admin_url('admin-post.php')),
                                'badgerbackup_download_backup',
                                'badgerbackup_nonce',
                            )); ?>">Download</a>
                            |
                            <a href="#"
                               class="submitdelete badgerbackup-delete-backup"
                               data-file="<?php echo esc_attr($backup->getFilename()); ?>">Delete</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
