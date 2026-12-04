<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

/** @var string $downloadFilename */
?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="badgerbackup-download-form" target="badgerbackup-download-frame">
    <input type="hidden" name="action" value="badgerbackup_download">
    <input type="hidden" name="file" value="<?php echo esc_attr($downloadFilename); ?>">
    <?php wp_nonce_field('badgerbackup_download_backup', 'badgerbackup_nonce'); ?>
    <button type="submit" class="button-link">Download</button>
</form>
