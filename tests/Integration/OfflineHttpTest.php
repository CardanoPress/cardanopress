<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use Tests\OfflineHttp;
use WP_UnitTestCase;

class OfflineHttpTest extends WP_UnitTestCase
{
    /** @return array<int, array{string}> */
    public function for_update_check(): array
    {
        return [
            ['_maybe_update_core'],
            ['_maybe_update_plugins'],
            ['_maybe_update_themes'],
        ];
    }

    /** @dataProvider for_update_check */
    public function test_update_check_is_unhooked(string $callback): void
    {
        $this->assertFalse(has_action('admin_init', $callback));
    }

    public function test_unstubbed_request_is_refused_and_reported(): void
    {
        $url = 'https://unstubbed.invalid/path';
        $notice = OfflineHttp::class . '::rejectUnstubbed';

        $this->setExpectedIncorrectUsage($notice);

        $this->assertWPError(wp_remote_get($url));
        $this->assertStringContainsString($url, $this->caught_doing_it_wrong[$notice] ?? '');
    }
}
