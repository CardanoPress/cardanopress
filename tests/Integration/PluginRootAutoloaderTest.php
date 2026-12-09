<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

class PluginRootAutoloaderTest extends TestCase
{
    /** @return array<int, array{string}> */
    public function for_manifest(): array
    {
        return [
            ['jetpack_autoload_classmap.php'],
            ['jetpack_autoload_filemap.php'],
        ];
    }

    /**
     * Other plugins' Jetpack autoloaders only recognise a plugin by the manifests under its root vendor/,
     * so the root carries stubs that hand back the bundled manifests from dependencies/vendor/.
     *
     * @dataProvider for_manifest
     */
    public function test_root_manifest_returns_the_bundled_manifest(string $manifest): void
    {
        $root = dirname(__DIR__, 2);
        $bundled = $root . '/dependencies/vendor/composer/' . $manifest;
        $stub = $root . '/vendor/composer/' . $manifest;

        $this->assertFileExists($stub);
        $this->assertSame(require $bundled, require $stub);
    }

    public function test_root_autoloader_exists(): void
    {
        $this->assertFileExists(dirname(__DIR__, 2) . '/vendor/autoload_packages.php');
    }
}
