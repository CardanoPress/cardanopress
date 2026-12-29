<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Installer;
use Tests\LoadDependencies;
use WP_UnitTestCase;

/**
 * A Demeter site with a testnet API Key whose testnet side still cannot read is told what to fix.
 */
class TestnetNetworkNoticeTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const CHOOSE = 'Demeter API Keys are saved for Preprod and Preview.';
    private const MISMATCH = 'testnet wallets query Preprod, but the Demeter API Key is saved for Preview only.';
    private const NOT_READY = 'needs a Demeter API Key';

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    /**
     * @param string[] $networks The Networks with a saved Demeter API Key.
     * @param array<string, mixed> $extra
     */
    private function save(array $networks, string $testnet = '', string $provider = 'demeter', array $extra = []): void
    {
        $keys = [];

        foreach (['mainnet', 'preprod', 'preview'] as $network) {
            $keys[$network] = in_array($network, $networks, true) ? 'blockfrost' . ucfirst($network) . 'Key' : '';
        }

        update_option(Admin::OPTION_KEY, $extra + [
            'chain_provider' => $provider,
            'chain_testnet' => $testnet,
            'demeter_api_key' => $keys,
        ]);
    }

    private function notice(string $method, string $screen = 'dashboard'): string
    {
        set_current_screen($screen);

        $installer = new Installer(new Application(CARDANOPRESS_FILE));

        ob_start();
        $installer->$method();

        return (string) ob_get_clean();
    }

    /** @return array<string, array{string}> */
    public function for_screen(): array
    {
        return [
            'dashboard' => ['dashboard'],
            // A data provider runs before setUp() loads the plugin's classes.
            'settings page' => ['toplevel_page_cardanopress'],
        ];
    }

    /** @dataProvider for_screen */
    public function test_two_keys_with_testnet_network_unset_ask_for_one(string $screen): void
    {
        $this->save(['preprod', 'preview']);

        $notice = $this->notice('noticeTestnetNetwork', $screen);

        $this->assertStringContainsString('<strong>CardanoPress</strong>: ' . self::CHOOSE, $notice);
        $this->assertStringContainsString(
            'Choose which one testnet wallets query as the Testnet Network in the <a href="'
                . admin_url('admin.php?page=' . Admin::OPTION_KEY) . '" target="_self">settings</a>.',
            $notice
        );
        $this->assertStringNotContainsString('is-dismissible', $notice);
    }

    public function test_a_key_for_the_other_network_names_the_mismatch(): void
    {
        $this->save(['mainnet', 'preview'], 'preprod');

        $notice = $this->notice('noticeTestnetNetwork');

        $this->assertStringContainsString('<strong>CardanoPress</strong>: ' . self::MISMATCH, $notice);
        $this->assertStringContainsString(
            'Choose Preview as the Testnet Network, or add a Preprod key, in the <a href="',
            $notice
        );
        $this->assertStringNotContainsString('is-dismissible', $notice);
    }

    /** @return array<string, array{string[], string, string, array<string, mixed>}> */
    public function for_no_notice(): array
    {
        $preprodProjectId = ['blockfrost_project_id' => ['mainnet' => '', 'testnet' => 'preprodOld']];

        return [
            'one key, testnet network unset' => [['preprod'], '', 'demeter', []],
            'two keys, a project id names one' => [['preprod', 'preview'], '', 'demeter', $preprodProjectId],
            'the key for the chosen network' => [['preview'], 'preview', 'demeter', []],
            'no demeter testnet key' => [['mainnet'], '', 'demeter', []],
            'nothing saved' => [[], '', 'demeter', []],
            'a blockfrost site, a project id names one' => [
                ['preprod', 'preview'],
                '',
                'blockfrost',
                $preprodProjectId,
            ],
        ];
    }

    /**
     * @dataProvider for_no_notice
     * @param string[] $networks
     * @param array<string, mixed> $extra
     */
    public function test_no_notice(array $networks, string $testnet, string $provider, array $extra): void
    {
        $this->save($networks, $testnet, $provider, $extra);

        $this->assertSame('', $this->notice('noticeTestnetNetwork'));
    }

    public function test_the_notice_shows_only_on_the_dashboard_and_settings_page(): void
    {
        $this->save(['preprod', 'preview']);

        $this->assertSame('', $this->notice('noticeTestnetNetwork', 'edit-post'));
        $this->assertSame('', $this->notice('noticeTestnetNetwork', 'plugins'));
    }

    public function test_the_notice_is_only_for_users_who_can_manage_options(): void
    {
        $this->save(['preprod', 'preview']);
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        $this->assertSame('', $this->notice('noticeTestnetNetwork'));
    }

    public function test_the_notice_is_gone_once_the_testnet_network_is_chosen(): void
    {
        $this->save(['preprod', 'preview']);
        $this->assertNotSame('', $this->notice('noticeTestnetNetwork'));

        $this->save(['preprod', 'preview'], 'preview');

        $this->assertSame('', $this->notice('noticeTestnetNetwork'));
    }

    /** @return array<string, array{string[], string, string}> */
    public function for_not_ready_notice_yields(): array
    {
        return [
            'two keys, dashboard' => [['preprod', 'preview'], '', 'dashboard'],
            'two keys, another screen' => [['preprod', 'preview'], '', 'edit-post'],
            'a mismatch, another screen' => [['preview'], 'preprod', 'plugins'],
        ];
    }

    /**
     * A key is saved, so asking for one would mislead.
     *
     * @dataProvider for_not_ready_notice_yields
     * @param string[] $networks
     */
    public function test_the_not_ready_notice_yields(array $networks, string $testnet, string $screen): void
    {
        $this->save($networks, $testnet);

        $this->assertSame('', $this->notice('noticeApplicationNotReady', $screen));
    }

    public function test_the_not_ready_notice_still_yields_for_users_who_cannot_see_the_notice(): void
    {
        $this->save(['preprod', 'preview']);
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        $this->assertSame('', $this->notice('noticeApplicationNotReady'));
    }

    public function test_the_not_ready_notice_shows_without_a_demeter_testnet_key(): void
    {
        $this->save([]);

        $this->assertStringContainsString(self::NOT_READY, $this->notice('noticeApplicationNotReady', 'edit-post'));
    }

    /** @return array<string, array{string[], string, string}> */
    public function for_blockfrost_site(): array
    {
        return [
            'two keys, testnet network unset' => [['preprod', 'preview'], '', self::CHOOSE],
            'a key for the other network' => [['preview'], 'preprod', self::MISMATCH],
        ];
    }

    /**
     * A saved Blockfrost Chain Provider is ignored, so its Demeter testnet API Keys get the testnet notice.
     *
     * @dataProvider for_blockfrost_site
     * @param string[] $networks
     */
    public function test_a_blockfrost_site_gets_the_testnet_notice_in_place_of_the_not_ready_one(
        array $networks,
        string $testnet,
        string $problem
    ): void {
        $this->save($networks, $testnet, 'blockfrost');

        $this->assertSame('', $this->notice('noticeApplicationNotReady'));
        $this->assertStringContainsString($problem, $this->notice('noticeTestnetNetwork'));
    }

    public function test_a_mismatch_beside_a_ready_mainnet_still_shows_the_notice(): void
    {
        $this->save(['mainnet', 'preview'], 'preprod');

        $this->assertSame('', $this->notice('noticeApplicationNotReady'));
        $this->assertStringContainsString(self::MISMATCH, $this->notice('noticeTestnetNetwork'));
    }
}
