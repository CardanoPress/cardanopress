<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

class PluggableReplacementTest extends TestCase
{
    /**
     * Framework 2.19.3 loads WordPress's pluggable functions early only for CardanoPress below 1.36.7, so from
     * 1.36.7 a plugin that loads after CardanoPress can still define its own. The test bootstrap has already
     * loaded the pluggable functions here, so WordPress boots in a fresh PHP process.
     */
    public function test_a_plugin_loading_after_cardanopress_replaces_wp_mail(): void
    {
        $script = dirname(__DIR__) . '/replace-pluggable.php';
        $mode = is_multisite() ? 'network' : 'site';

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . $mode . ' 2>&1', $output, $code);

        $this->assertSame(['OK'], $output);
        $this->assertSame(0, $code);
    }
}
