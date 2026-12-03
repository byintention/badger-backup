<?php

declare(strict_types=1);

define('TESTS_PLUGIN_DIR', dirname(__DIR__));

require_once TESTS_PLUGIN_DIR . '/vendor/autoload.php';

if (! defined('WP_CORE_DIR')) {
    $_wp_core_dir = getenv('WP_CORE_DIR');

    if (! $_wp_core_dir) {
        $_wp_core_dir = rtrim(sys_get_temp_dir(), '/\\') . '/wordpress';
    }

    define('WP_CORE_DIR', $_wp_core_dir);
}

$_tests_dir = getenv('WP_TESTS_DIR');

if (! $_tests_dir) {
    $_tests_dir = rtrim(sys_get_temp_dir(), '/\\') . '/wordpress-tests-lib';
}

if (! file_exists($_tests_dir . '/includes/functions.php')) {
    echo "Could not find {$_tests_dir}/includes/functions.php. Run composer test from the plugin directory." . PHP_EOL;
    exit(1);
}

if (! defined('WP_TESTS_PHPUNIT_POLYFILLS_PATH')) {
    define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', TESTS_PLUGIN_DIR . '/vendor/yoast/phpunit-polyfills');
}

require_once $_tests_dir . '/includes/functions.php';

/**
 * Load the plugin once WordPress has defined ABSPATH.
 */
function _manually_load_plugin(): void
{
    require TESTS_PLUGIN_DIR . '/badgerbackup.php';
}

tests_add_filter('muplugins_loaded', '_manually_load_plugin');

require $_tests_dir . '/includes/bootstrap.php';
