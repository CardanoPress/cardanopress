<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

class BundledDependenciesTest extends TestCase
{
    /**
     * The development vendor/ is already loaded in this process and provides functions the shipped
     * bundle may lack, so the bundle is exercised in a fresh PHP process that never sees vendor/.
     */
    public function test_bundled_dependencies_work_without_the_development_vendor(): void
    {
        $script = dirname(__DIR__) . '/bundled-dependencies.php';

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $code);

        $this->assertSame(['OK'], $output);
        $this->assertSame(0, $code);
    }
}
