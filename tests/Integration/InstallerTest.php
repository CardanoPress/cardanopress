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

    private const BLOCKFROST_SITE = ['blockfrost_project_id' => ['mainnet' => 'mainnetAbc', 'testnet' => '']];

    /** @param array<string, mixed> $stored */
    private function shutdownNotice(
        string $role = 'administrator',
        bool $dismissed = false,
        string $extraCapability = '',
        bool $superAdmin = false,
        array $stored = self::BLOCKFROST_SITE,
        string $today = '2026-12-13'
    ): string {
        update_option('cardanopress', $stored);

        $userId = self::factory()->user->create(['role' => $role]);

        if ($superAdmin && is_multisite()) {
            grant_super_admin($userId);
        }

        if ('' !== $extraCapability) {
            (new WP_User($userId))->add_cap($extraCapability);
        }

        wp_set_current_user($userId);

        $application = new Application(CARDANOPRESS_FILE);

        // The notices read the profile the application caches for the request.
        $application->userProfile()->dismissNotice('blockfrost', ! $dismissed);

        $installer = new class ($application) extends Installer {
            public string $today;

            protected function today(): string
            {
                return $this->today;
            }
        };
        $installer->today = $today;

        ob_start();
        $installer->noticeBlockfrostShutdown();

        return (string) ob_get_clean();
    }

    /** On a network, the super admin is the administrator who holds `activate_plugins`. */
    private function administratorNotice(bool $dismissed = false, string $today = '2026-12-13'): string
    {
        return $this->shutdownNotice('administrator', $dismissed, '', true, self::BLOCKFROST_SITE, $today);
    }

    public function test_shutdown_notice_names_the_dates_and_how_to_switch(): void
    {
        $notice = $this->administratorNotice();

        $this->assertStringContainsString('December 15, 2026', $notice);
        $this->assertStringContainsString('December 30, 2026', $notice);
        $this->assertStringContainsString('January 31, 2027', $notice);
        $this->assertStringContainsString('Demeter API Key', $notice);
        $this->assertStringContainsString('admin.php?page=cardanopress', $notice);
    }

    /** @return array<string, array{string, string[], string[]}> */
    public function for_day(): array
    {
        return [
            'the day preview closes' => ['2026-12-15', ['December 15, 2026', 'December 30, 2026'], []],
            'after preview closes' => ['2026-12-16', ['December 30, 2026'], ['December 15, 2026']],
            'after preprod closes' => ['2026-12-31', ['January 31, 2027'], ['December 30, 2026']],
            'after mainnet closes' => ['2027-02-01', ['has shut down'], ['January 31, 2027', 'is shutting down']],
        ];
    }

    /**
     * @dataProvider for_day
     * @param string[] $shown
     * @param string[] $hidden
     */
    public function test_shutdown_notice_names_only_the_dates_to_come(string $today, array $shown, array $hidden): void
    {
        $notice = $this->administratorNotice(false, $today);

        foreach ($shown as $text) {
            $this->assertStringContainsString($text, $notice);
        }

        foreach ($hidden as $text) {
            $this->assertStringNotContainsString($text, $notice);
        }
    }

    public function test_shutdown_notice_is_dismissible(): void
    {
        $this->assertStringContainsString('is-dismissible', $this->administratorNotice());
        $this->assertSame('', $this->administratorNotice(true));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_not_on_blockfrost(): array
    {
        return [
            'demeter chosen beside a project id' => [['chain_provider' => 'demeter'] + self::BLOCKFROST_SITE],
            'nothing saved' => [[]],
        ];
    }

    /**
     * @dataProvider for_not_on_blockfrost
     * @param array<string, mixed> $stored
     */
    public function test_shutdown_notice_is_only_for_sites_on_blockfrost(array $stored): void
    {
        $this->assertSame('', $this->shutdownNotice('administrator', false, '', true, $stored));
    }

    public function test_shutdown_notice_is_only_for_administrators(): void
    {
        $this->assertSame('', $this->shutdownNotice('subscriber'));
    }

    public function test_shutdown_notice_is_hidden_from_site_administrators_on_a_network(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('A site administrator holds activate_plugins only on a network.');
        }

        $this->assertSame('', $this->shutdownNotice());
    }

    public function test_network_admin_shutdown_notice_has_the_same_text(): void
    {
        $siteNotice = $this->shutdownNotice('administrator', false, 'manage_network_plugins');

        set_current_screen('dashboard-network');

        $networkNotice = $this->shutdownNotice('administrator', false, 'manage_network_plugins');

        $this->assertNotSame('', $networkNotice);
        $this->assertSame($siteNotice, $networkNotice);
    }

    public function test_network_admin_shutdown_notice_is_dismissible(): void
    {
        set_current_screen('dashboard-network');

        $notice = $this->shutdownNotice('subscriber', false, 'manage_network_plugins');
        $dismissedNotice = $this->shutdownNotice('subscriber', true, 'manage_network_plugins');

        $this->assertStringContainsString('is-dismissible', $notice);
        $this->assertSame('', $dismissedNotice);
    }

    public function test_network_admin_shutdown_notice_is_hidden_from_site_administrators(): void
    {
        set_current_screen('dashboard-network');

        $this->assertSame('', $this->shutdownNotice());
    }

    public function test_not_ready_notice_names_the_chain_provider(): void
    {
        update_option('cardanopress', []);
        $installer = new Installer(new Application(CARDANOPRESS_FILE));

        ob_start();
        $installer->noticeApplicationNotReady();
        $notice = (string) ob_get_clean();

        $this->assertStringContainsString('needs an API Key from its Chain Provider', $notice);
        $this->assertStringNotContainsString('Blockfrost', $notice);
    }

    public function test_not_ready_notice_is_hidden_once_a_side_is_ready(): void
    {
        update_option('cardanopress', ['demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey']]);
        $installer = new Installer(new Application(CARDANOPRESS_FILE));

        ob_start();
        $installer->noticeApplicationNotReady();

        $this->assertSame('', ob_get_clean());
    }

    public function test_only_the_shutdown_notice_is_hooked_to_network_admin(): void
    {
        $installer = new Installer(new Application(CARDANOPRESS_FILE));
        $installer->setupHooks();

        $notices = [
            'noticeApplicationNotReady',
            'noticeTestnetNetwork',
            'noticeBlockfrostShutdown',
            'noticeApiKeyWarnings',
            'noticePluginReview',
            'noticePossibleIssues',
            'noticeMemberPages',
        ];

        foreach ($notices as $notice) {
            $this->assertNotFalse(has_action('admin_notices', [$installer, $notice]), $notice);
            $this->assertSame(
                'noticeBlockfrostShutdown' === $notice,
                false !== has_action('network_admin_notices', [$installer, $notice]),
                $notice
            );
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
