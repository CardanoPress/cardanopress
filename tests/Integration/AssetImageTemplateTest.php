<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use Tests\LoadDependencies;
use WP_UnitTestCase;

class AssetImageTemplateTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    /** @param array<string, mixed> $asset */
    private function render(array $asset): string
    {
        ob_start();
        include getcwd() . '/templates/part/asset-image.php';

        return (string) ob_get_clean();
    }

    public function test_images_load_lazily(): void
    {
        $html = $this->render([
            'parsed_image' => 'https://ipfs.filebase.io/ipfs/QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM',
            'packed_name' => 'kermage',
        ]);

        $this->assertMatchesRegularExpression('/<img\b[^>]*\sloading="lazy"/', $html);
        $this->assertMatchesRegularExpression('/<img\b[^>]*\sdecoding="async"/', $html);
    }
}
