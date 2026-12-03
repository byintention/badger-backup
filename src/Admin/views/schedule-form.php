<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

use BackupBadger\Backup\BackupType;
use BackupBadger\Schedule\Frequency;

/** @var string $id */
/** @var \BackupBadger\Schedule\Schedule|null $schedule */

$currentType = $schedule?->type() ?? BackupType::Complete;
$currentFrequency = $schedule?->frequency() ?? Frequency::Weekly;
$currentMaxBackups = $schedule?->maxBackups() ?? 3;
$currentStartTime = $schedule?->startTime() ?? '00:00';
$currentStartDay = $schedule?->startDay() ?? 0;
$currentExcludes = $schedule ? implode("\n", $schedule->excludeRules()) : '';
?>

<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <input type="hidden" name="action" value="badgerbackup_save_schedule">
    <input type="hidden" name="schedule_id" value="<?php echo esc_attr($id); ?>">
    <?php wp_nonce_field('badgerbackup_save_schedule', 'badgerbackup_nonce'); ?>

    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><label for="badgerbackup-type-<?php echo esc_attr($id); ?>">Backup Type</label></th>
            <td>
                <select name="type" id="badgerbackup-type-<?php echo esc_attr($id); ?>">
                    <?php foreach (BackupType::cases() as $type): ?>
                        <option value="<?php echo esc_attr($type->value); ?>"
                                <?php selected($type->value, $currentType->value); ?>>
                            <?php echo esc_html($type->label()); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="badgerbackup-freq-<?php echo esc_attr($id); ?>">Frequency</label></th>
            <td>
                <select name="frequency" id="badgerbackup-freq-<?php echo esc_attr($id); ?>">
                    <?php foreach (Frequency::cases() as $freq): ?>
                        <?php if ($freq === Frequency::TwiceDaily) continue; ?>
                        <option value="<?php echo esc_attr($freq->value); ?>"
                                <?php selected($freq->value, $currentFrequency->value); ?>>
                            <?php echo esc_html($freq->label()); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
        </tr>
        <tr class="badgerbackup-day-of-week-row" <?php if (! in_array($currentFrequency, [Frequency::Weekly, Frequency::Fortnightly], true)) echo 'style="display:none;"'; ?>>
            <th scope="row"><label for="badgerbackup-dow-<?php echo esc_attr($id); ?>">Day of Week</label></th>
            <td>
                <select name="start_day_dow" id="badgerbackup-dow-<?php echo esc_attr($id); ?>">
                    <?php
                    $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
                    foreach ($days as $num => $label): ?>
                        <option value="<?php echo esc_attr((string) $num); ?>"
                                <?php selected($num, $currentStartDay); ?>>
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
        </tr>
        <tr class="badgerbackup-day-of-month-row" <?php if ($currentFrequency !== Frequency::Monthly) echo 'style="display:none;"'; ?>>
            <th scope="row"><label for="badgerbackup-dom-<?php echo esc_attr($id); ?>">Day of Month</label></th>
            <td>
                <select name="start_day_dom" id="badgerbackup-dom-<?php echo esc_attr($id); ?>">
                    <?php for ($d = 1; $d <= 28; $d++): ?>
                        <option value="<?php echo esc_attr((string) $d); ?>"
                                <?php selected($d, $currentStartDay); ?>>
                            <?php echo esc_html((string) $d); ?>
                        </option>
                    <?php endfor; ?>
                </select>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="badgerbackup-time-<?php echo esc_attr($id); ?>">Start Time</label></th>
            <td>
                <input type="time" name="start_time" id="badgerbackup-time-<?php echo esc_attr($id); ?>"
                       value="<?php echo esc_attr($currentStartTime); ?>">
                <p class="description">
                    Time of day for the first run (<?php echo esc_html(wp_timezone_string()); ?>).
                    <?php if ($schedule !== null): ?>
                        <?php $nextRun = $schedule->nextRunTime(); ?>
                        <?php if ($nextRun !== null): ?>
                            Next run: <?php echo esc_html(wp_date('M j, Y g:i A', $nextRun)); ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="badgerbackup-max-<?php echo esc_attr($id); ?>">Keep</label></th>
            <td>
                <input type="number" name="max_backups" id="badgerbackup-max-<?php echo esc_attr($id); ?>"
                       value="<?php echo esc_attr((string) $currentMaxBackups); ?>"
                       min="1" max="100" class="small-text">
                <span class="description">backups (older ones are automatically deleted)</span>
            </td>
        </tr>
    </table>

    <div class="badgerbackup-excludes-section" <?php if ($currentType === BackupType::Database) echo 'style="display:none;"'; ?>>
        <?php require __DIR__ . '/schedule-form-excludes.php'; ?>
    </div>

    <?php submit_button($schedule !== null ? 'Update Schedule' : 'Create Schedule'); ?>
</form>
