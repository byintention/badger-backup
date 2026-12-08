<?php

declare(strict_types=1);

/**
 * Proves the WordPress test suite booted this plugin.
 */
final class PluginLoadTest extends WP_UnitTestCase
{
    public function test_plugin_booted(): void
    {
        $this->assertTrue(class_exists(BackupBadger\Plugin::class));
        $this->assertSame('0.5.2', BADGERBACKUP_VERSION);
        $this->assertSame('0.5.2', get_option('badgerbackup_version'));
    }
}
