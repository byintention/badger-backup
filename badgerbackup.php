<?php
/**
 * Plugin Name: BadgerBackup
 * Description: Scheduled and manual backups of your WordPress files and database.
 * Version: 0.3.5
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

define('BADGERBACKUP_VERSION', '0.3.5');
define('BADGERBACKUP_FILE', __FILE__);
define('BADGERBACKUP_DIR', __DIR__);
define('BADGERBACKUP_BASENAME', plugin_basename(__FILE__));

define('BADGERBACKUP_GITEA_REPO', 'byintention/BadgerBackup');
define('BADGERBACKUP_GITEA_API_LATEST_RELEASE', 'https://gitea.com/api/v1/repos/' . BADGERBACKUP_GITEA_REPO . '/releases/latest');
define('BADGERBACKUP_GITEA_RELEASES_LATEST', 'https://gitea.com/' . BADGERBACKUP_GITEA_REPO . '/releases/latest');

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

/**
 * Gitea update checker.
 *
 * Mirrors the update approach used in `wp-carehub`.
 */
add_filter('site_transient_update_plugins', static function ($transient) {
    if (! is_object($transient) || empty($transient->checked) || ! is_array($transient->checked)) {
        return $transient;
    }

    $pluginSlug = plugin_basename(BADGERBACKUP_FILE);

    if (! isset($transient->checked[$pluginSlug])) {
        return $transient;
    }

    $current = ltrim((string) $transient->checked[$pluginSlug], 'v');

    $response = wp_remote_get(BADGERBACKUP_GITEA_API_LATEST_RELEASE, [
        'headers' => ['Accept' => 'application/json'],
        'timeout' => 10,
    ]);

    if (is_wp_error($response)) {
        return $transient;
    }

    if ((int) wp_remote_retrieve_response_code($response) !== 200) {
        return $transient;
    }

    $release = json_decode((string) wp_remote_retrieve_body($response));

    if (! is_object($release) || empty($release->tag_name)) {
        return $transient;
    }

    $remote = ltrim((string) $release->tag_name, 'v');

    if (version_compare($current, $remote, '>=')) {
        return $transient;
    }

    // Prefer an attached release asset (a proper WP-ready zip with correct folder name),
    // fallback to Gitea's source archive zipball.
    $downloadUrl = '';

    $expectedNames = [
        'BadgerBackup-' . $remote . '.zip',
        'badgerbackup-' . $remote . '.zip',
        'badgerbackup-v' . $remote . '.zip',
        'BadgerBackup-v' . $remote . '.zip',
    ];

    if (isset($release->assets) && is_array($release->assets)) {
        foreach ($expectedNames as $expected) {
            foreach ($release->assets as $asset) {
                if (! is_object($asset) || empty($asset->name)) {
                    continue;
                }

                if ((string) $asset->name !== $expected) {
                    continue;
                }

                if (isset($asset->browser_download_url) && is_string($asset->browser_download_url) && $asset->browser_download_url !== '') {
                    $downloadUrl = $asset->browser_download_url;
                    break 2;
                }
            }
        }
    }

    if ($downloadUrl === '') {
        $downloadUrl = is_string($release->zipball_url ?? null) ? $release->zipball_url : '';
    }

    if ($downloadUrl === '') {
        return $transient;
    }

    if (! function_exists('get_plugin_data')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    $pluginData = get_plugin_data(BADGERBACKUP_FILE);

    $transient->response[$pluginSlug] = (object) [
        'id'          => $pluginSlug,
        'slug'        => dirname($pluginSlug),
        'plugin'      => $pluginSlug,
        'new_version' => $remote,
        'url'         => (string) ($pluginData['PluginURI'] ?? ''),
        'package'     => $downloadUrl,
        'tested'      => get_bloginfo('version'),
    ];

    return $transient;
});

add_filter('plugins_api', static function ($res, $action, $args) {
    if ($action !== 'plugin_information') {
        return $res;
    }

    if (! is_object($args) || empty($args->slug)) {
        return $res;
    }

    $pluginSlug = plugin_basename(BADGERBACKUP_FILE);

    if ($args->slug !== dirname($pluginSlug)) {
        return $res;
    }

    if (! function_exists('get_plugin_data')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    $pluginData = get_plugin_data(BADGERBACKUP_FILE);

    return (object) [
        'name'           => (string) ($pluginData['Name'] ?? 'BadgerBackup'),
        'slug'           => (string) $args->slug,
        'version'        => (string) ($pluginData['Version'] ?? BADGERBACKUP_VERSION),
        'author'         => (string) ($pluginData['Author'] ?? ''),
        'author_profile' => (string) ($pluginData['AuthorURI'] ?? ''),
        'last_updated'   => gmdate('Y-m-d H:i:s'),
        'sections'       => [
            'description' => (string) ($pluginData['Description'] ?? ''),
        ],
        'download_link'  => BADGERBACKUP_GITEA_RELEASES_LATEST,
        'requires'       => (string) ($pluginData['RequiresWP'] ?? '6.4'),
        'requires_php'   => (string) ($pluginData['RequiresPHP'] ?? '8.3'),
        'tested'         => get_bloginfo('version'),
    ];
}, 20, 3);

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
