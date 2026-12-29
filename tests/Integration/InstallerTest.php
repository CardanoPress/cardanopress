<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Installer;
use PBWebDev\CardanoPress\Profile;
use Tests\LoadDependencies;
use WP_UnitTestCase;
use WP_User;

class InstallerTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }
    }

    public function tear_down(): void
    {
        unset($GLOBALS['wp_hasher']);

        parent::tear_down();
    }

    /** Saved by a site on Blockfrost, before the upgrade step removes it. */
    private const BLOCKFROST_SITE = [
        'chain_provider' => 'blockfrost',
        'blockfrost_project_id' => ['mainnet' => 'mainnetAbc', 'testnet' => 'preprodAbc'],
    ];

    /** An administrator who can manage the plugin, a super admin on a network. */
    private function administrator(): int
    {
        $userId = self::factory()->user->create(['role' => 'administrator']);

        if (is_multisite()) {
            grant_super_admin($userId);
        }

        wp_set_current_user($userId);

        return $userId;
    }

    /** What the core notices print on a hook, for an administrator who dismissed none of them. */
    private function noticesOn(string $hook, string $screen): string
    {
        update_option('cardanopress', self::BLOCKFROST_SITE);
        $this->administrator();
        set_current_screen($screen);

        $application = new Application(CARDANOPRESS_FILE);

        // The notices read the profile the application caches for the request.
        foreach (['blockfrost', 'review'] as $type) {
            $application->userProfile()->dismissNotice($type, true);
        }

        remove_all_actions($hook);
        (new Installer($application))->setupHooks();

        ob_start();
        do_action($hook);

        return (string) ob_get_clean();
    }

    /** @return array<string, array{string}> */
    public function for_admin_screen(): array
    {
        return [
            'the dashboard' => ['dashboard'],
            'the settings' => ['toplevel_page_cardanopress'],
        ];
    }

    /** @dataProvider for_admin_screen */
    public function test_no_notice_names_blockfrost(string $screen): void
    {
        $notices = $this->noticesOn('admin_notices', $screen);

        $this->assertStringContainsString('cardanopress_notice_review', $notices);
        $this->assertStringNotContainsString('Blockfrost', $notices);
        $this->assertStringNotContainsString('shut', $notices);
    }

    public function test_no_notice_shows_in_network_admin(): void
    {
        $this->assertSame('', $this->noticesOn('network_admin_notices', 'dashboard-network'));
    }

    public function test_an_upgrade_resets_the_review_notice_and_leaves_the_blockfrost_one(): void
    {
        $userId = $this->administrator();
        $profile = new Profile(new WP_User($userId));
        $profile->dismissNotice('review');
        $profile->dismissNotice('blockfrost');

        (new Installer(new Application(CARDANOPRESS_FILE)))->setupHooks();
        do_action('cardanopress_upgrading', '2.0.1', '2.1.0');

        $this->assertFalse($profile->isDismissedNotice('review'));
        $this->assertTrue($profile->isDismissedNotice('blockfrost'));
    }

    /** @dataProvider for_admin_screen */
    public function test_not_ready_notice_names_demeter_and_links_to_the_settings(string $screen): void
    {
        $notices = $this->noticesOn('admin_notices', $screen);

        $this->assertStringContainsString('needs a Demeter API Key', $notices);
        $this->assertStringContainsString('admin.php?page=cardanopress', $notices);
    }

    public function test_not_ready_notice_is_hidden_once_a_side_is_ready(): void
    {
        update_option('cardanopress', ['demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey']]);
        $installer = new Installer(new Application(CARDANOPRESS_FILE));

        ob_start();
        $installer->noticeApplicationNotReady();

        $this->assertSame('', ob_get_clean());
    }

    public function test_the_notices_are_hooked_to_site_admin_only(): void
    {
        $installer = new Installer(new Application(CARDANOPRESS_FILE));
        $installer->setupHooks();

        $notices = [
            'noticeApplicationNotReady',
            'noticeTestnetNetwork',
            'noticeApiKeyWarnings',
            'noticePluginReview',
            'noticePossibleIssues',
            'noticeMemberPages',
        ];

        foreach ($notices as $notice) {
            $this->assertNotFalse(has_action('admin_notices', [$installer, $notice]), $notice);
        }

        $networkCallbacks = isset($GLOBALS['wp_filter']['network_admin_notices'])
            ? array_merge(...array_values($GLOBALS['wp_filter']['network_admin_notices']->callbacks))
            : [];

        foreach ($networkCallbacks as $callback) {
            $this->assertNotSame($installer, is_array($callback['function']) ? $callback['function'][0] : null);
        }
    }

    /**
     * Network-activated plugins load before WordPress defines its cookie constants, so looking the user up
     * then breaks the request.
     *
     * The application caches the profile for the request, so this runs in a process of its own.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_profile_waits_for_init_when_loaded_before_it(): void
    {
        $userId = self::factory()->user->create(['role' => 'administrator']);
        (new Profile(new WP_User($userId)))->dismissNotice('review');

        $lookups = 0;
        add_filter('determine_current_user', function ($user) use (&$lookups) {
            $lookups++;

            return $user;
        });

        $initCallbacks = $GLOBALS['wp_filter']['init']->callbacks[0] ?? [];
        $initCount = $GLOBALS['wp_actions']['init'];
        unset($GLOBALS['wp_actions']['init']);
        $GLOBALS['current_user'] = null;

        try {
            $installer = new Installer(new Application(CARDANOPRESS_FILE));
        } finally {
            $GLOBALS['wp_actions']['init'] = $initCount;
        }

        $queued = array_diff_key($GLOBALS['wp_filter']['init']->callbacks[0] ?? [], $initCallbacks);

        $this->assertSame(0, $lookups);
        $this->assertCount(1, $queued);

        wp_set_current_user($userId);
        call_user_func(current($queued)['function']);

        ob_start();
        $installer->noticePluginReview();

        $this->assertEmpty(ob_get_clean());
    }

    public function test_old_password_update_skips_a_user_whose_password_cannot_be_hashed(): void
    {
        $userId = self::factory()->user->create();
        $profile = new Profile(new WP_User($userId));
        $profile->saveNetwork('mainnet');
        $profile->saveWallet('addr1wallet');
        $profile->saveStake('stake1address');
        $password = (new WP_User($userId))->user_pass;

        // wp_hash_password() hands back whatever a plugin's own $wp_hasher returns.
        $GLOBALS['wp_hasher'] = new class {
            public function CheckPassword(string $password, string $hash): bool
            {
                return true;
            }

            /** @return null */
            public function HashPassword(string $password)
            {
                return null;
            }
        };

        $installer = new class (new Application(CARDANOPRESS_FILE)) extends Installer {
            /** @var array<int, array{string, string}> */
            public array $logs = [];

            protected function log(string $message, string $level = 'info'): void
            {
                $this->logs[] = [$level, $message];
            }
        };
        $installer->updateOldPasswords();

        clean_user_cache($userId);
        $this->assertSame($password, (new WP_User($userId))->user_pass);
        $this->assertContains(['error', "Could not update user $userId"], $installer->logs);
        $this->assertNotContains(['info', "Updated user $userId"], $installer->logs);
    }
}
