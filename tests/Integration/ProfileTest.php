<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Profile;
use Tests\LoadDependencies;
use WP_UnitTestCase;
use WP_User;

class ProfileTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    public function test_stored_assets_point_saved_gateway_links_at_the_current_gateway(): void
    {
        $user = self::factory()->user->create_and_get();
        assert($user instanceof WP_User);

        $profile = new Profile($user);
        $cid = 'QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM';

        $profile->saveAssets([
            ['packed_name' => 'legacy', 'parsed_image' => "https://ipfs.blockfrost.dev/ipfs/$cid"],
            ['packed_name' => 'bare', 'parsed_image' => "https://ipfs.blockfrost.dev/ipfs$cid"],
            ['packed_name' => 'custom', 'parsed_image' => "https://other.example.com/ipfs/$cid"],
            ['packed_name' => 'no image'],
            ['packed_name' => 'odd image', 'parsed_image' => ['not', 'a', 'string']],
            'not an asset',
        ]);

        $this->assertSame([
            ['packed_name' => 'legacy', 'parsed_image' => "https://ipfs.filebase.io/ipfs/$cid"],
            ['packed_name' => 'bare', 'parsed_image' => "https://ipfs.filebase.io/ipfs/$cid"],
            ['packed_name' => 'custom', 'parsed_image' => "https://other.example.com/ipfs/$cid"],
            ['packed_name' => 'no image'],
            ['packed_name' => 'odd image', 'parsed_image' => ['not', 'a', 'string']],
            'not an asset',
        ], $profile->storedAssets());
    }
}
