<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Installer;
use PBWebDev\CardanoPress\Templates;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class MemberPagesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const TEMPLATES = [
        'member_collection' => 'cardanopress/page/Collection.php',
        'member_dashboard' => 'cardanopress/page/Dashboard.php',
        'member_delegation' => 'cardanopress/page/Delegation.php',
        'member_payment' => 'cardanopress/page/Payment.php',
        'member_split' => 'cardanopress/page/Split.php',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        delete_option(Admin::OPTION_KEY);
        delete_option(Installer::DATA_PREFIX . 'version');
    }

    private function createPages(): void
    {
        (new Templates(dirname(CARDANOPRESS_FILE) . '/templates'))->createPages();
    }

    private function activate(): void
    {
        $installer = new class (new Application(CARDANOPRESS_FILE)) extends Installer {
            protected function log(string $message, string $level = 'info'): void
            {
            }
        };

        $installer->setupHooks();
        $installer->activate();
    }

    /** @return array<string, mixed> */
    private function memberPages(): array
    {
        $optionsValue = (array) get_option(Admin::OPTION_KEY, []);
        $pages = array_filter(
            $optionsValue,
            static function (string $key): bool {
                return 0 === strpos($key, 'member_');
            },
            ARRAY_FILTER_USE_KEY
        );

        ksort($pages);

        return $pages;
    }

    private function countPages(): int
    {
        return count(get_posts(['post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1]));
    }

    private function assertMemberPagesHaveTheirTemplates(): void
    {
        $pages = $this->memberPages();

        $this->assertSame(array_keys(self::TEMPLATES), array_keys($pages));

        foreach (self::TEMPLATES as $key => $template) {
            $this->assertSame('page', get_post_type($pages[$key]), $key);
            $this->assertSame($template, get_post_meta($pages[$key], '_wp_page_template', true), $key);
        }
    }

    public function test_a_fresh_site_gets_a_published_page_for_each_member_page(): void
    {
        $this->createPages();

        $this->assertMemberPagesHaveTheirTemplates();

        foreach ($this->memberPages() as $key => $pageId) {
            $this->assertSame('publish', get_post_status($pageId), $key);
        }
    }

    public function test_the_index_guard_file_is_not_a_member_page(): void
    {
        $this->createPages();

        $this->assertArrayNotHasKey('member_ndex', (array) get_option(Admin::OPTION_KEY, []));
        $this->assertNull(get_page_by_path('ndex'));
    }

    public function test_existing_pages_without_a_template_are_reused_by_slug(): void
    {
        $dashboard = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Dashboard']);
        $collection = self::factory()->post->create([
            'post_type' => 'page',
            'post_title' => 'Collection',
            'meta_input' => ['_wp_page_template' => 'default'],
        ]);

        $this->createPages();

        $pages = $this->memberPages();

        $this->assertSame($dashboard, $pages['member_dashboard']);
        $this->assertSame($collection, $pages['member_collection']);
        $this->assertMemberPagesHaveTheirTemplates();
        $this->assertNull(get_page_by_path('dashboard-2'));
    }

    public function test_a_page_using_another_template_is_left_alone(): void
    {
        $payment = self::factory()->post->create([
            'post_type' => 'page',
            'post_title' => 'Payment',
            'meta_input' => ['_wp_page_template' => 'custom.php'],
        ]);

        $this->createPages();

        $this->assertNotSame($payment, $this->memberPages()['member_payment']);
        $this->assertSame('custom.php', get_post_meta($payment, '_wp_page_template', true));
        $this->assertMemberPagesHaveTheirTemplates();
    }

    public function test_an_attachment_with_the_same_slug_is_not_taken_as_a_page(): void
    {
        $attachment = self::factory()->attachment->create([
            'post_title' => 'Dashboard',
            'post_name' => 'dashboard',
            'post_mime_type' => 'image/png',
        ]);

        $this->createPages();

        $this->assertNotSame($attachment, $this->memberPages()['member_dashboard']);
        $this->assertSame('', get_post_meta($attachment, '_wp_page_template', true));
        $this->assertMemberPagesHaveTheirTemplates();
    }

    public function test_creating_again_keeps_the_stored_pages(): void
    {
        $this->createPages();
        $pages = $this->memberPages();
        $count = $this->countPages();

        $this->createPages();

        $this->assertSame($pages, $this->memberPages());
        $this->assertSame($count, $this->countPages());
    }

    public function test_activating_on_a_fresh_site_creates_the_member_pages(): void
    {
        $this->activate();

        $this->assertMemberPagesHaveTheirTemplates();
        $this->assertSame(count(self::TEMPLATES), $this->countPages());
    }

    public function test_activating_again_keeps_the_member_pages(): void
    {
        $this->activate();
        $pages = $this->memberPages();
        $count = $this->countPages();

        $this->activate();

        $this->assertSame($pages, $this->memberPages());
        $this->assertSame($count, $this->countPages());
    }

    public function test_activating_a_site_that_was_installed_before_creates_no_pages(): void
    {
        update_option(Installer::DATA_PREFIX . 'version', '1.29.0');
        update_option(Admin::OPTION_KEY, ['payment_address' => []]);

        $this->activate();

        $this->assertSame([], $this->memberPages());
        $this->assertSame(0, $this->countPages());
    }
}
