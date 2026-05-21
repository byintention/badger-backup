<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

use BackupBadger\Backup\BackupType;

/** @var list<\SplFileInfo> $backups */
/** @var BackupType $backupType */

// Complete/File backups produce *-files-*.zip, Database backups produce *-database-*.sql(.gz).
// Filter by filename pattern so each tab only shows its own backups.
$filtered = array_filter($backups, static function (\SplFileInfo $b) use ($backupType): bool {
    $name = $b->getFilename();

    return match ($backupType) {
        BackupType::Database => str_contains($name, '-database-')
            && (str_ends_with($name, '.sql') || str_ends_with($name, '.sql.gz')),
        BackupType::File,
        BackupType::Complete => str_contains($name, '-files-') && str_ends_with($name, '.zip'),
    };
});
?>

<?php if ($filtered === []): ?>
    <p class="description">No backups yet.</p>
<?php else: ?>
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
            <?php foreach ($filtered as $backup): ?>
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
