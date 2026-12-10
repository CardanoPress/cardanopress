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

    private function shutdownNotice(
        string $phpVersion,
        string $role = 'administrator',
        bool $dismissed = false,
        string $extraCapability = '',
        bool $superAdmin = false
    ): string {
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
            public string $phpVersion;

            protected function phpVersion(): string
            {
                return $this->phpVersion;
            }
        };
        $installer->phpVersion = $phpVersion;

        ob_start();
        $installer->noticeBlockfrostShutdown();

        return (string) ob_get_clean();
    }

    /** On a network, the super admin is the administrator who holds `activate_plugins`. */
    private function administratorNotice(string $phpVersion, bool $dismissed = false): string
    {
        return $this->shutdownNotice($phpVersion, 'administrator', $dismissed, '', true);
    }

    public function test_shutdown_notice_names_the_dates_and_the_next_requirements(): void
    {
        $notice = $this->administratorNotice('7.4.33');

        $this->assertStringContainsString('December 15, 2026', $notice);
        $this->assertStringContainsString('December 30, 2026', $notice);
        $this->assertStringContainsString('January 31, 2027', $notice);
        $this->assertStringContainsString('Demeter', $notice);
        $this->assertStringContainsString('PHP 8.2', $notice);
        $this->assertStringContainsString('7.4.33', $notice);
    }

    /** @return array<string, array{string, bool}> */
    public function for_php_version(): array
    {
        return [
            '7.4' => ['7.4.33', false],
            'last 8.1' => ['8.1.99', false],
            'first 8.2' => ['8.2.0', true],
            'later 8.x' => ['8.3.14', true],
        ];
    }

    /** @dataProvider for_php_version */
    public function test_shutdown_notice_is_dismissible_only_from_php_8_2(string $phpVersion, bool $dismissible): void
    {
        $notice = $this->administratorNotice($phpVersion);

        $this->assertNotSame('', $notice);
        $this->assertSame($dismissible, false !== strpos($notice, 'is-dismissible'));
        $this->assertSame($dismissible, '' === $this->administratorNotice($phpVersion, true));
    }

    public function test_shutdown_notice_is_only_for_administrators(): void
    {
        $this->assertSame('', $this->shutdownNotice('7.4.33', 'subscriber'));
    }

    public function test_shutdown_notice_is_hidden_from_site_administrators_on_a_network(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('A site administrator holds activate_plugins only on a network.');
        }

        $this->assertSame('', $this->shutdownNotice('7.4.33'));
    }

    public function test_network_admin_shutdown_notice_has_the_same_text(): void
    {
        $siteNotice = $this->shutdownNotice('7.4.33', 'administrator', false, 'manage_network_plugins');

        set_current_screen('dashboard-network');

        $networkNotice = $this->shutdownNotice('7.4.33', 'administrator', false, 'manage_network_plugins');

        $this->assertNotSame('', $networkNotice);
        $this->assertSame($siteNotice, $networkNotice);
    }

    /** @dataProvider for_php_version */
    public function test_network_admin_shutdown_notice_is_dismissible_only_from_php_8_2(
        string $phpVersion,
        bool $dismissible
    ): void {
        set_current_screen('dashboard-network');

        $notice = $this->shutdownNotice($phpVersion, 'subscriber', false, 'manage_network_plugins');
        $dismissedNotice = $this->shutdownNotice($phpVersion, 'subscriber', true, 'manage_network_plugins');

        $this->assertNotSame('', $notice);
        $this->assertSame($dismissible, false !== strpos($notice, 'is-dismissible'));
        $this->assertSame($dismissible, '' === $dismissedNotice);
    }

    public function test_network_admin_shutdown_notice_is_hidden_from_site_administrators(): void
    {
        set_current_screen('dashboard-network');

        $this->assertSame('', $this->shutdownNotice('7.4.33'));
    }

    public function test_only_the_shutdown_notice_is_hooked_to_network_admin(): void
    {
        $installer = new Installer(new Application(CARDANOPRESS_FILE));
        $installer->setupHooks();

        $notices = [
            'noticeApplicationNotReady',
            'noticeBlockfrostShutdown',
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

        // On PHP 7.4, wp_hash_password() returns null for a filtered algorithm that password_hash() rejects.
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
