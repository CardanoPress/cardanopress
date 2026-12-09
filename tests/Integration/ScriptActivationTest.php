<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

class ScriptActivationTest extends TestCase
{
    /**
     * Scripts and the REST API activate plugins without loading the admin file helpers, which the test
     * bootstrap has already loaded here, so activation runs in a fresh PHP process that boots WordPress on
     * its own.
     */
    public function test_activating_without_the_admin_file_helpers_protects_the_logs(): void
    {
        $script = dirname(__DIR__) . '/activate-plugin.php';
        $mode = is_multisite() ? 'network' : 'site';

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . $mode . ' 2>&1', $output, $code);

        $this->assertSame(['OK'], $output);
        $this->assertSame(0, $code);
    }
}
