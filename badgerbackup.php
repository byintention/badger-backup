<?php
/**
 * Plugin Name: BadgerBackup
 * Description: Scheduled and manual backups of your WordPress files and database.
 * Plugin URI: https://github.com/byintention/badger-backup
 * Update URI: https://github.com/byintention/badger-backup
 * Version: 0.5.2
 * Requires PHP: 8.3
 * Requires at least: 6.4
 * Author: Nick Hayward
 * Author URI: https://byintention.co
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: badgerbackup
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('BADGERBACKUP_VERSION', '0.5.2');
define('BADGERBACKUP_FILE', __FILE__);
define('BADGERBACKUP_DIR', __DIR__);
define('BADGERBACKUP_BASENAME', plugin_basename(__FILE__));

define('BADGERBACKUP_GITHUB_API_LATEST_RELEASE', 'https://api.github.com/repos/byintention/badger-backup/releases/latest');
define('BADGERBACKUP_GITHUB_ASSET_PREFIX', 'https://github.com/byintention/badger-backup/releases/download/');
define('BADGERBACKUP_GITHUB_RELEASES_LATEST', 'https://github.com/byintention/badger-backup/releases/latest');

$autoloader = __DIR__ . '/vendor/autoload.php';

if (! file_exists($autoloader)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>';
        echo '<strong>BadgerBackup:</strong> Composer dependencies are not installed. ';
        echo 'Run <code>composer install</code> in the plugin directory.';
        echo '</p></div>';
    });
    return;
}

require_once $autoloader;

if (! BackupBadger\Requirements::meetsMinimumVersions()) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>';
        echo '<strong>BadgerBackup:</strong> Requires PHP 8.3+ and WordPress 6.4+.';
        echo '</p></div>';
    });
    return;
}

BackupBadger\Update\GithubUpdater::register();

register_activation_hook(__FILE__, static function (): void {
    if (! BackupBadger\Requirements::meetsMinimumVersions()) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            'BadgerBackup requires PHP 8.3+ and WordPress 6.4+.',
            'Plugin Activation Error',
            ['back_link' => true]
        );
    }

    BackupBadger\Plugin::activate();
});

register_deactivation_hook(__FILE__, static function (): void {
    BackupBadger\Plugin::deactivate();
});

BackupBadger\Plugin::instance()->boot();
