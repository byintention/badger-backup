<?php

declare(strict_types=1);

namespace BackupBadger\Update;

/**
 * Gitea release checker with transient caching and admin-page scoping.
 *
 * Avoids blocking wp-admin on every screen load (mirrors wp-carehub approach).
 */
final class GiteaUpdater
{
    private const string TRANSIENT = 'badgerbackup_gitea_release';
    /** @var list<string> */
    private const array ALLOWED_DOWNLOAD_HOSTS = ['gitea.com'];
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

        if (isset($transient->response[$pluginSlug]) || isset($transient->no_update[$pluginSlug])) {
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

        if (version_compare($current, $remote, '<') && $release->download_url !== '') {
            $transient->response[$pluginSlug] = (object) [
                'id'          => $pluginSlug,
                'slug'        => dirname($pluginSlug),
                'plugin'      => $pluginSlug,
                'new_version' => $remote,
                'url'         => (string) ($pluginData['PluginURI'] ?? ''),
                'package'     => $release->download_url,
                'tested'      => get_bloginfo('version'),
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
        $response = wp_remote_get(BADGERBACKUP_GITEA_API_LATEST_RELEASE, [
            'headers'     => ['Accept' => 'application/json'],
            'timeout'     => self::HTTP_TIMEOUT,
            'redirection' => 2,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            set_site_transient(self::TRANSIENT, (object) ['error' => true], self::FAIL_TTL);

            return null;
        }

        $release = json_decode((string) wp_remote_retrieve_body($response));

        if (! is_object($release) || empty($release->tag_name)) {
            set_site_transient(self::TRANSIENT, (object) ['error' => true], self::FAIL_TTL);

            return null;
        }

        $remote = ltrim((string) $release->tag_name, 'v');
        $downloadUrl = self::resolveDownloadUrl($release, $remote);

        if ($downloadUrl === '') {
            set_site_transient(self::TRANSIENT, (object) ['error' => true], self::FAIL_TTL);

            return null;
        }

        $cached = (object) [
            'tag_name'      => (string) $release->tag_name,
            'download_url'  => $downloadUrl,
        ];

        set_site_transient(self::TRANSIENT, $cached, self::CACHE_TTL);

        return $cached;
    }

    private static function resolveDownloadUrl(object $release, string $remoteVersion): string
    {
        $expectedNames = [
            'BadgerBackup-' . $remoteVersion . '.zip',
            'badgerbackup-' . $remoteVersion . '.zip',
            'badgerbackup-v' . $remoteVersion . '.zip',
            'BadgerBackup-v' . $remoteVersion . '.zip',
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
                        $trusted = self::trustedDownloadUrl($asset->browser_download_url);

                        if ($trusted !== '') {
                            return $trusted;
                        }
                    }
                }
            }
        }

        return '';
    }

    /**
     * Accept only HTTPS downloads from Gitea. No zipball fallback.
     */
    private static function trustedDownloadUrl(string $url): string
    {
        $parts = wp_parse_url($url);

        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || ! in_array($host, self::ALLOWED_DOWNLOAD_HOSTS, true)) {
            return '';
        }

        return $url;
    }
}
