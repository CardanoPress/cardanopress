<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Installer;
use PBWebDev\CardanoPress\Profile;
use Tests\LoadDependencies;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

class MemberPagesNoticeTest extends WP_Ajax_UnitTestCase
{
    use LoadDependencies;

    private const MEMBER_PAGES = [
        'member_collection',
        'member_dashboard',
        'member_delegation',
        'member_payment',
        'member_split',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        delete_option(Admin::OPTION_KEY);
    }

    private function installer(): Installer
    {
        return new class (new Application(CARDANOPRESS_FILE)) extends Installer {
            // The application keeps the first profile it builds for the whole test run.
            protected function initialize(): void
            {
                parent::initialize();
                $this->setProfile(new Profile(wp_get_current_user()));
            }

            protected function log(string $message, string $level = 'info'): void
            {
            }
        };
    }

    private function logIn(string $role = 'administrator'): int
    {
        $userId = self::factory()->user->create(['role' => $role]);

        wp_set_current_user($userId);

        return $userId;
    }

    private function notice(): string
    {
        ob_start();
        $this->installer()->noticeMemberPages();

        return (string) ob_get_clean();
    }

    /** Dismisses the notice the way the dismiss script does: by the id of its element. */
    private function dismiss(string $notice): void
    {
        $this->assertSame(1, preg_match('/id="cardanopress_notice_([^"]+)"/', $notice, $matches));

        (new Profile(wp_get_current_user()))->dismissNotice($matches[1] ?? '');
    }

    /** @return string The die message: empty when the action ran to its end, `-1` when it refused. */
    private function createPagesAction(string $nonce): string
    {
        $_POST['_wpnonce'] = $nonce;
        $_REQUEST['_wpnonce'] = $nonce;
        $this->_last_response = '';
        $level = ob_get_level();
        $message = 'returned without dying';

        ob_start();

        try {
            $this->installer()->createPagesAction();
        } catch (WPAjaxDieContinueException | WPAjaxDieStopException $exception) {
            $message = $exception->getMessage();
        }

        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        return $message;
    }

    /** @return array<string, int> */
    private function memberPages(): array
    {
        $optionsValue = (array) get_option(Admin::OPTION_KEY, []);
        $pages = array_filter(
            $optionsValue,
            static function ($pageId, string $key): bool {
                return 0 === strpos($key, 'member_') && ! empty($pageId);
            },
            ARRAY_FILTER_USE_BOTH
        );

        ksort($pages);

        return $pages;
    }

    private function countPages(): int
    {
        return count(get_posts(['post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1]));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_unassigned_member_pages(): array
    {
        return [
            'never saved' => [[]],
            'other settings saved' => [['payment_address' => []]],
            'every member page empty' => [array_fill_keys(self::MEMBER_PAGES, '')],
        ];
    }

    /**
     * @dataProvider for_unassigned_member_pages
     * @param array<string, mixed> $optionsValue
     */
    public function test_the_notice_offers_to_create_the_pages_while_none_is_assigned(array $optionsValue): void
    {
        update_option(Admin::OPTION_KEY, $optionsValue);
        $this->logIn();

        $notice = $this->notice();

        $this->assertStringContainsString('is-dismissible', $notice);
        $this->assertStringContainsString('cardanopress-notice', $notice);
        $this->assertStringContainsString('cardanopress_create_pages', $notice);
        $this->assertStringContainsString(wp_create_nonce('cardanopress_create_pages'), $notice);
    }

    public function test_the_notice_is_hidden_once_any_member_page_is_assigned(): void
    {
        $split = self::factory()->post->create(['post_type' => 'page']);
        update_option(Admin::OPTION_KEY, array_merge(
            array_fill_keys(self::MEMBER_PAGES, ''),
            ['member_split' => $split]
        ));
        $this->logIn();

        $this->assertSame('', $this->notice());
    }

    /** @return array<string, array{string}> */
    public function for_role_without_settings_access(): array
    {
        return [
            'editor' => ['editor'],
            'subscriber' => ['subscriber'],
        ];
    }

    /** @dataProvider for_role_without_settings_access */
    public function test_the_notice_is_only_for_users_who_can_manage_the_settings(string $role): void
    {
        $this->logIn($role);

        $this->assertSame('', $this->notice());
    }

    public function test_a_dismissed_notice_stays_hidden(): void
    {
        $this->logIn();

        $this->dismiss($this->notice());

        $this->assertSame('', $this->notice());
    }

    public function test_the_action_is_hooked_to_admin_ajax(): void
    {
        $installer = $this->installer();
        $installer->setupHooks();

        $this->assertNotFalse(has_action('wp_ajax_cardanopress_create_pages', [$installer, 'createPagesAction']));
    }

    public function test_the_action_creates_the_pages_and_the_notice_goes_away(): void
    {
        $this->logIn();

        $this->assertSame('', $this->createPagesAction(wp_create_nonce('cardanopress_create_pages')));
        $this->assertSame(self::MEMBER_PAGES, array_keys($this->memberPages()));

        foreach ($this->memberPages() as $key => $pageId) {
            $this->assertSame('page', get_post_type($pageId), $key);
            $this->assertSame('publish', get_post_status($pageId), $key);
        }

        $this->assertSame('', $this->notice());
    }

    public function test_the_action_reuses_an_existing_page_with_the_same_slug(): void
    {
        $dashboard = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Dashboard']);
        $this->logIn();

        $this->createPagesAction(wp_create_nonce('cardanopress_create_pages'));

        $this->assertSame($dashboard, $this->memberPages()['member_dashboard']);
        $this->assertSame(count(self::MEMBER_PAGES), $this->countPages());
    }

    public function test_the_action_refuses_a_missing_or_wrong_nonce(): void
    {
        $this->logIn();

        $this->assertSame('-1', $this->createPagesAction(''));
        $this->assertSame('-1', $this->createPagesAction(wp_create_nonce('cardanopress_dismiss_notice')));
        $this->assertSame([], $this->memberPages());
        $this->assertSame(0, $this->countPages());
    }

    /** @dataProvider for_role_without_settings_access */
    public function test_the_action_refuses_users_who_cannot_manage_the_settings(string $role): void
    {
        $this->logIn($role);

        $this->assertSame('-1', $this->createPagesAction(wp_create_nonce('cardanopress_create_pages')));
        $this->assertSame([], $this->memberPages());
        $this->assertSame(0, $this->countPages());
    }

    public function test_the_action_leaves_the_pages_alone_once_one_is_assigned(): void
    {
        $dashboard = self::factory()->post->create(['post_type' => 'page']);
        $chosen = [
            'member_dashboard' => $dashboard,
            'member_payment' => '',
        ];
        update_option(Admin::OPTION_KEY, $chosen);
        $this->logIn();

        $this->assertSame('', $this->createPagesAction(wp_create_nonce('cardanopress_create_pages')));
        $this->assertSame($chosen, get_option(Admin::OPTION_KEY));
        $this->assertSame(1, $this->countPages());
    }

    public function test_on_a_network_each_site_keeps_its_own_notice_and_pages(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Only a network has more than one site.');
        }

        $userId = $this->logIn();
        $otherSite = self::factory()->blog->create();
        add_user_to_blog($otherSite, $userId, 'administrator');

        $this->assertFalse(is_super_admin($userId));

        $this->dismiss($this->notice());
        $this->assertSame('', $this->notice());

        switch_to_blog($otherSite);

        try {
            $this->assertNotSame('', $this->notice());
            $this->assertSame('', $this->createPagesAction(wp_create_nonce('cardanopress_create_pages')));
            $this->assertSame(self::MEMBER_PAGES, array_keys($this->memberPages()));
            $this->assertSame('', $this->notice());
        } finally {
            restore_current_blog();
        }

        $this->assertSame([], $this->memberPages());
        $this->assertSame(0, $this->countPages());
    }
}
