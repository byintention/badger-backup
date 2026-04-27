<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

use BackupBadger\Backup\Excludes;

/** @var string $currentExcludes */

$defaults = Excludes::defaults();
?>

<table class="form-table">
    <tr>
        <th scope="row"><label for="badgerbackup-excludes-<?php echo esc_attr($id); ?>">Exclude Rules</label></th>
        <td>
            <textarea name="excludes" id="badgerbackup-excludes-<?php echo esc_attr($id); ?>"
                      rows="6" class="large-text code"><?php echo esc_textarea($currentExcludes); ?></textarea>
            <p class="description">
                One rule per line. Relative paths or filenames. Use <code>*</code> as a wildcard.<br>
                Example: <code>wp-content/cache</code>, <code>*.log</code>, <code>node_modules</code>
            </p>

            <?php if ($defaults !== []): ?>
                <p class="description">
                    <strong>Always excluded:</strong>
                    <?php echo esc_html(implode(', ', $defaults)); ?>
                </p>
            <?php endif; ?>
        </td>
    </tr>
</table>
