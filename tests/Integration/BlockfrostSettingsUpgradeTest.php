<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\NullHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Actions\AdminAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Installer;
use ReflectionMethod;
use ReflectionProperty;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;

/**
 * The upgrade that keeps each site's testnet Network and deletes its Blockfrost settings, run the way a
 * site runs it: on an admin request, with core's settings-save hooks in place.
 */
class BlockfrostSettingsUpgradeTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const POOL_ID = 'pool1pu5jlj4q9w9jlxeu370a3c9myx47md5j5m2str0naunn2q3lkdy';
    private const DEMETER_KEYS = [
        'mainnet' => 'blockfrostMainnetKey',
        'preprod' => 'blockfrostPreprodKey',
        'preview' => 'blockfrostPreviewKey',
    ];

    /** @var string[] The URL of each Chain Provider and WordPress HTTP request, in order. */
    private array $requested = [];
    private int $writes = 0;
    private ?Application $previous = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        $instance = new ReflectionProperty(Application::class, 'instance');

        if ($instance->isInitialized()) {
            $this->previous = $instance->getValue();
        }

        $this->requested = [];
        $this->writes = 0;
        $requested = &$this->requested;
        $writes = &$this->writes;

        ChainSettings::useHandler(static function (RequestInterface $request) use (&$requested) {
            $requested[] = (string) $request->getUri();

            return Create::promiseFor(new Response(404, [], '{}'));
        });

        add_filter('pre_http_request', static function ($response, array $args, string $url) use (&$requested) {
            $requested[] = $url;

            return ['headers' => [], 'body' => '', 'response' => ['code' => 404, 'message' => ''], 'cookies' => []];
        }, 10, 3);

        add_action('update_option_' . Admin::OPTION_KEY, static function () use (&$writes): void {
            $writes++;
        });

        add_action('cardanopress_blockfrost_init', static function (Blockfrost $blockfrost): void {
            $blockfrost->useLogger(new Logger('blockfrost', [new NullHandler()]));
        });
    }

    public function tear_down(): void
    {
        OfflineChain::register();

        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    /**
     * Stores the option and the version core last ran, then sets core up as a site has it on an admin
     * request: the settings fields the save sanitizes against, the settings-save hooks and the installer.
     *
     * @param array<string, mixed> $stored
     */
    private function site(array $stored, string $recordedVersion = '2.0.0'): Installer
    {
        update_option('cardanopress_version', $recordedVersion);
        update_option(Admin::OPTION_KEY, $stored);

        $this->writes = 0;
        $application = new Application(CARDANOPRESS_FILE);
        $admin = (new ReflectionProperty(Application::class, 'admin'))->getValue($application);

        foreach (['testnetNetworkFields', 'demeterFields', 'poolDelegationFields'] as $method) {
            (new ReflectionMethod(Admin::class, $method))->invoke($admin);
        }

        (new AdminAction())->setupHooks();

        // WordPress's own admin_init callbacks send headers, which a test run cannot.
        remove_all_actions('admin_init');

        $installer = new Installer($application);
        $installer->setupHooks();

        return $installer;
    }

    /**
     * @param string[]              $demeterNetworks The Networks with a saved Demeter API Key.
     * @param array<string, string> $projectIds
     * @return array<string, mixed>
     */
    private function stored(
        array $demeterNetworks,
        array $projectIds,
        string $provider = '',
        string $testnet = ''
    ): array {
        return [
            'chain_provider' => $provider,
            'chain_testnet' => $testnet,
            'demeter_api_key' => array_intersect_key(self::DEMETER_KEYS, array_flip($demeterNetworks))
                + ['mainnet' => '', 'preprod' => '', 'preview' => ''],
            'blockfrost_project_id' => $projectIds + ['mainnet' => '', 'testnet' => ''],
        ];
    }

    /** @return array<string, array{array<string, mixed>, string, string, bool}> */
    public function for_testnet_network(): array
    {
        $preprod = ['mainnet' => 'mainnetOld', 'testnet' => 'preprodOld'];
        $preview = ['testnet' => 'previewOld'];

        return [
            'a saved testnet network' => [$this->stored([], $preprod, '', 'preview'), 'preview', 'preview', false],
            'one demeter testnet key' => [$this->stored(['preview'], $preprod), '', 'preview', true],
            'two demeter testnet keys and a blockfrost prefix' => [
                $this->stored(['preprod', 'preview'], $preview),
                'preview',
                'preview',
                true,
            ],
            'no demeter testnet key and a blockfrost prefix' => [
                $this->stored(['mainnet'], $preview),
                'preview',
                'preview',
                false,
            ],
            'on blockfrost with demeter api keys' => [
                $this->stored(['mainnet', 'preprod', 'preview'], $preprod, 'blockfrost'),
                'preprod',
                'preprod',
                true,
            ],
            'on blockfrost without a demeter api key' => [
                $this->stored([], $preprod, 'blockfrost'),
                'preprod',
                'preprod',
                false,
            ],
        ];
    }

    /**
     * The testnet Network a site reads before the upgrade is the one it reads after it.
     *
     * @dataProvider for_testnet_network
     * @param array<string, mixed> $stored
     */
    public function test_the_upgrade_keeps_the_testnet_network(
        array $stored,
        string $savedTestnet,
        string $network,
        bool $testnetReady
    ): void {
        $this->site($stored);

        $this->assertSame($network, ChainSettings::current()->network('testnet'), 'before the upgrade');

        do_action('admin_init');

        $saved = get_option(Admin::OPTION_KEY);
        $settings = ChainSettings::current();

        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
        $this->assertNotSame('blockfrost', $saved['chain_provider'] ?? '');
        $this->assertSame($savedTestnet, $saved['chain_testnet'] ?? '');
        $this->assertSame(array_filter($stored['demeter_api_key']), array_filter($saved['demeter_api_key']));
        $this->assertSame($network, $settings->network('testnet'));
        $this->assertSame($testnetReady, $settings->isReady('testnet'));
        $this->assertSame(1, $this->writes);
        $this->assertSame([], $this->requested);
    }

    public function test_running_the_upgrade_again_changes_nothing(): void
    {
        $this->site($this->stored(['preprod', 'preview'], ['testnet' => 'preprodOld'], 'blockfrost'));

        do_action('admin_init');
        $upgraded = get_option(Admin::OPTION_KEY);
        $this->writes = 0;

        do_action('admin_init');

        $this->assertSame($upgraded, get_option(Admin::OPTION_KEY));
        $this->assertSame(0, $this->writes);
    }

    public function test_the_upgrade_runs_when_the_recorded_version_is_current(): void
    {
        $version = (new Application(CARDANOPRESS_FILE))->getData('Version');

        $this->site($this->stored(['mainnet'], ['testnet' => 'previewOld']), $version);

        do_action('admin_init');

        $saved = get_option(Admin::OPTION_KEY);

        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
        $this->assertSame('preview', $saved['chain_testnet']);
        $this->assertSame($version, get_option('cardanopress_version'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_leftovers(): array
    {
        return [
            'an empty project id group' => [['blockfrost_project_id' => []]],
            'blockfrost chosen without project ids' => [['chain_provider' => 'blockfrost']],
        ];
    }

    /**
     * @dataProvider for_leftovers
     * @param array<string, mixed> $stored
     */
    public function test_the_upgrade_clears_what_is_left_of_blockfrost(array $stored): void
    {
        $this->site($stored + ['demeter_api_key' => self::DEMETER_KEYS]);

        do_action('admin_init');

        $saved = get_option(Admin::OPTION_KEY);

        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
        $this->assertArrayNotHasKey('chain_provider', $saved);
        $this->assertSame(self::DEMETER_KEYS, $saved['demeter_api_key']);
        $this->assertSame(1, $this->writes);
    }

    public function test_a_site_without_blockfrost_settings_is_not_written(): void
    {
        $this->site(['chain_testnet' => 'preprod', 'demeter_api_key' => self::DEMETER_KEYS]);

        do_action('admin_init');

        $this->assertSame(0, $this->writes);
    }

    /**
     * A pool with no data on a Network with a Demeter API Key is what a settings save looks up.
     *
     * @return array<string, mixed>
     */
    private function poolSite(): array
    {
        $projectIds = ['mainnet' => 'mainnetOld', 'testnet' => 'preprodOld'];

        return $this->stored(['mainnet', 'preprod'], $projectIds, 'blockfrost')
            + [
                'delegation_pool_id' => ['mainnet' => self::POOL_ID, 'testnet' => ''],
                'delegation_pool_data' => [],
            ];
    }

    public function test_the_upgrade_sends_no_request(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->site($this->poolSite());

        do_action('admin_init');

        $saved = get_option(Admin::OPTION_KEY);

        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
        $this->assertSame([], $saved['delegation_pool_data']);
        $this->assertSame([], $this->requested);
        $this->assertFalse(get_transient(AdminAction::KEY_WARNINGS_PREFIX . get_current_user_id()));
    }

    public function test_a_settings_save_after_the_upgrade_runs_its_checks(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->site($this->poolSite());

        do_action('admin_init');

        $posted = get_option(Admin::OPTION_KEY);
        $posted['demeter_api_key']['preview'] = self::DEMETER_KEYS['preview'];

        update_option(Admin::OPTION_KEY, $posted);

        $this->assertNotSame([], $this->requested);
        $this->assertStringContainsString('pools/' . self::POOL_ID, implode(' ', $this->requested));
        $this->assertStringContainsString('cardano-preview.blockfrost-m1.dmtr.host', implode(' ', $this->requested));
    }

    /**
     * The settings page shows what the upgrade stored, so its first save posts it back.
     */
    public function test_the_first_settings_save_keeps_the_testnet_network(): void
    {
        $this->site($this->stored(['preprod', 'preview'], ['testnet' => 'previewOld'], 'blockfrost'));

        do_action('admin_init');

        $upgraded = get_option(Admin::OPTION_KEY);

        update_option(Admin::OPTION_KEY, [
            'chain_testnet' => $upgraded['chain_testnet'],
            'demeter_api_key' => $upgraded['demeter_api_key'],
        ]);

        $saved = get_option(Admin::OPTION_KEY);

        $this->assertSame('preview', $saved['chain_testnet']);
        $this->assertSame($upgraded['demeter_api_key'], $saved['demeter_api_key']);
        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
    }

    public function test_activation_runs_the_upgrade(): void
    {
        $installer = $this->site($this->stored(['mainnet'], ['testnet' => 'preprodOld'], 'blockfrost'));

        $installer->activate();

        $saved = get_option(Admin::OPTION_KEY);

        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
        $this->assertSame('preprod', $saved['chain_testnet']);
        $this->assertSame([], $this->requested);
    }

    public function test_each_site_of_a_network_is_upgraded_on_its_own_admin_request(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Only a network has several sites.');
        }

        $other = self::factory()->blog->create();
        $stored = $this->stored([], ['testnet' => 'previewOld'], 'blockfrost');

        switch_to_blog($other);
        update_option('cardanopress_version', '2.0.0');
        update_option(Admin::OPTION_KEY, $stored);
        restore_current_blog();

        $this->site($stored);

        do_action('admin_init');

        $this->assertArrayNotHasKey('blockfrost_project_id', get_option(Admin::OPTION_KEY));

        switch_to_blog($other);
        $this->assertSame($stored, get_option(Admin::OPTION_KEY));

        do_action('admin_init');

        $saved = get_option(Admin::OPTION_KEY);
        restore_current_blog();

        $this->assertArrayNotHasKey('blockfrost_project_id', $saved);
        $this->assertSame('preview', $saved['chain_testnet']);
    }
}
