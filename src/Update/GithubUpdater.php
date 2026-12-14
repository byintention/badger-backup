<?php

declare(strict_types=1);

namespace BackupBadger\Update;

/**
 * GitHub release checker with transient caching and admin-page scoping.
 *
 * Avoids blocking wp-admin on every screen load. Installs badgerbackup.zip only.
 */
final class GithubUpdater
{
    private const string TRANSIENT = 'badgerbackup_github_release';
    private const string ASSET_NAME = 'badgerbackup.zip';
    private const int CACHE_TTL = 12 * HOUR_IN_SECONDS;
    private const int FAIL_TTL = 30 * MINUTE_IN_SECONDS;
    private const int HTTP_TIMEOUT = 3;

    public static function register(): void
    {
        add_filter('site_transient_update_plugins', [self::class, 'filterUpdatePlugins'], 20);
        add_filter('plugins_api', [self::class, 'filterPluginsApi'], 20, 3);
    }

    /**
     * @param mixed $transient
     * @return mixed
     */
    public static function filterUpdatePlugins($transient)
    {
        if (! is_object($transient) || empty($transient->checked) || ! is_array($transient->checked)) {
            return $transient;
        }

        $pluginSlug = BADGERBACKUP_BASENAME;

        if (! isset($transient->checked[$pluginSlug])) {
            return $transient;
        }

        $release = self::getCachedRelease();

        if ($release === null) {
            return $transient;
        }

        $current = ltrim((string) $transient->checked[$pluginSlug], 'v');
        $remote = ltrim((string) $release->tag_name, 'v');

        if (! function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $pluginData = get_plugin_data(BADGERBACKUP_FILE);

        if (isset($transient->response[$pluginSlug])) {
            unset($transient->response[$pluginSlug]);
        }

        if (isset($transient->no_update[$pluginSlug])) {
            unset($transient->no_update[$pluginSlug]);
        }

        if (version_compare($current, $remote, '<') && $release->download_url !== '') {
            $transient->response[$pluginSlug] = (object) [
                'id'          => $pluginSlug,
                'slug'        => dirname($pluginSlug),
                'plugin'      => $pluginSlug,
                'new_version' => $remote,
                'url'         => (string) ($pluginData['PluginURI'] ?? ''),
                'package'     => $release->download_url,
                'tested'      => get_bloginfo('version'),
                'icons'       => self::icons(),
            ];
        } else {
            $transient->no_update[$pluginSlug] = (object) [
                'id'          => $pluginSlug,
                'slug'        => dirname($pluginSlug),
                'plugin'      => $pluginSlug,
                'new_version' => $current,
                'url'         => (string) ($pluginData['PluginURI'] ?? ''),
                'package'     => '',
                'tested'      => get_bloginfo('version'),
                'icons'       => self::icons(),
            ];
        }

        return $transient;
    }

    /**
     * @param mixed $res
     * @param mixed $args
     * @return mixed
     */
    public static function filterPluginsApi($res, string $action, $args)
    {
        if ($action !== 'plugin_information') {
            return $res;
        }

        if (! is_object($args) || empty($args->slug)) {
            return $res;
        }

        $pluginSlug = BADGERBACKUP_BASENAME;

        if ($args->slug !== dirname($pluginSlug)) {
            return $res;
        }

        if (! function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $pluginData = get_plugin_data(BADGERBACKUP_FILE);
        $releases = 'https://github.com/byintention/badger-backup/releases';

        return (object) [
            'name'           => (string) ($pluginData['Name'] ?? 'BadgerBackup'),
            'slug'           => (string) $args->slug,
            'version'        => (string) ($pluginData['Version'] ?? BADGERBACKUP_VERSION),
            'author'         => (string) ($pluginData['Author'] ?? ''),
            'author_profile' => (string) ($pluginData['AuthorURI'] ?? ''),
            'last_updated'   => gmdate('Y-m-d H:i:s'),
            'sections'       => [
                'description' => (string) ($pluginData['Description'] ?? ''),
                'changelog'   => '<p><a href="' . esc_url($releases) . '">View releases</a></p>',
            ],
            'download_link'  => BADGERBACKUP_GITHUB_RELEASES_LATEST,
            'requires'       => (string) ($pluginData['RequiresWP'] ?? '6.4'),
            'requires_php'   => (string) ($pluginData['RequiresPHP'] ?? '8.3'),
            'tested'         => get_bloginfo('version'),
            'icons'          => self::icons(),
            'banners'        => [
                'low'  => plugins_url('assets/banner-772x250.png', BADGERBACKUP_FILE),
                'high' => plugins_url('assets/banner-1544x500.png', BADGERBACKUP_FILE),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function icons(): array
    {
        return [
            '1x' => plugins_url('assets/icon-128x128.png', BADGERBACKUP_FILE),
            '2x' => plugins_url('assets/icon-256x256.png', BADGERBACKUP_FILE),
        ];
    }

    private static function getCachedRelease(): ?object
    {
        $cached = get_site_transient(self::TRANSIENT);

        if (is_object($cached)) {
            if (! empty($cached->error)) {
                return null;
            }

            if (! empty($cached->tag_name)) {
                return $cached;
            }
        }

        if (! self::shouldFetchLive()) {
            return null;
        }

        return self::fetchAndCacheRelease();
    }

    private static function shouldFetchLive(): bool
    {
        if (wp_doing_cron()) {
            return true;
        }

        if (! is_admin()) {
            return false;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen !== null && in_array($screen->id, ['plugins', 'update-core', 'update'], true)) {
            return true;
        }

        $pagenow = $GLOBALS['pagenow'] ?? '';

        return in_array($pagenow, ['plugins.php', 'update-core.php', 'update.php'], true);
    }

    private static function fetchAndCacheRelease(): ?object
    {
        $response = wp_remote_get(BADGERBACKUP_GITHUB_API_LATEST_RELEASE, [
            'headers'     => [
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'BadgerBackup/' . BADGERBACKUP_VERSION,
            ],
            'timeout'     => self::HTTP_TIMEOUT,
            'redirection' => 2,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            set_site_transient(self::TRANSIENT, (object) ['error' => true], self::FAIL_TTL);

            return null;
        }

        $release = json_decode((string) wp_remote_retrieve_body($response));
        $downloadUrl = is_object($release) ? self::resolveDownloadUrl($release) : '';

        if (! is_object($release) || empty($release->tag_name) || $downloadUrl === '') {
            set_site_transient(self::TRANSIENT, (object) ['error' => true], self::FAIL_TTL);

            return null;
        }

        $cached = (object) [
            'tag_name'     => (string) $release->tag_name,
            'download_url' => $downloadUrl,
        ];

        set_site_transient(self::TRANSIENT, $cached, self::CACHE_TTL);

        return $cached;
    }

    /**
     * Download URL for the badgerbackup.zip asset, or an empty string.
     * Source archives are ignored.
     */
    private static function resolveDownloadUrl(object $release): string
    {
        if (! isset($release->assets) || ! is_array($release->assets)) {
            return '';
        }

        foreach ($release->assets as $asset) {
            if (! is_object($asset)) {
                continue;
            }

            $name = (string) ($asset->name ?? '');
            $url = (string) ($asset->browser_download_url ?? '');

            if ($name !== self::ASSET_NAME || ! str_starts_with($url, BADGERBACKUP_GITHUB_ASSET_PREFIX)) {
                continue;
            }

            return $url;
        }

        return '';
    }
}
