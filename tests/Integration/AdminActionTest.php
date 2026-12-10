<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\NullHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Actions\AdminAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Blockfrost;
use ReflectionMethod;
use ReflectionProperty;
use Tests\LoadDependencies;
use Tests\MakesAccessible;
use WP_UnitTestCase;

class AdminActionTest extends WP_UnitTestCase
{
    use LoadDependencies;
    use MakesAccessible;

    private const POOL_ID = 'pool1pu5jlj4q9w9jlxeu370a3c9myx47md5j5m2str0naunn2q3lkdy';
    private const OTHER_POOL_ID = 'pool1z5uqdk7dzdxaae5633fqfcu2eqzy3a3rgtuvy087fdld7yws0xt';

    /** @var string[] Chain Provider request paths, in order. */
    private array $requested = [];
    /** @var string[] The testnet API Key loaded for each Chain Provider client, in order. */
    private array $testnetKeys = [];
    private ?Application $previous = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        $instance = $this->accessible(new ReflectionProperty(Application::class, 'instance'));

        if ($instance->isInitialized()) {
            $this->previous = $instance->getValue();
        }

        $this->requested = [];
        $this->testnetKeys = [];
        $requested = &$this->requested;
        $testnetKeys = &$this->testnetKeys;

        // OfflineHttp sees only WordPress HTTP; the Chain Provider client is Guzzle, so swap it here.
        $record = static function (Blockfrost $blockfrost) use (&$requested, &$testnetKeys): void {
            $testnetKeys[] = Blockfrost::getProjectId('testnet');
            $blockfrost->useLogger(new Logger('blockfrost', [new NullHandler()]));
            $blockfrost->setClient(new BlockfrostClient('tester', HandlerStack::create(
                static function (RequestInterface $request) use (&$requested) {
                    $requested[] = $request->getUri()->getPath();

                    return Create::promiseFor(new Response(404, [], '{}'));
                }
            )));
        };

        add_action('cardanopress_blockfrost_init', $record);

        Blockfrost::useProjectIds('mainnetKey', 'testnetKey');
    }

    public function tear_down(): void
    {
        Blockfrost::useProjectIds('', '');

        if (null !== $this->previous) {
            $this->accessible(new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    /**
     * Stores the option, registers the fields the save sanitizes against, then hooks the action.
     *
     * @param array<string, mixed> $stored
     */
    private function settingsPage(array $stored): void
    {
        update_option(Admin::OPTION_KEY, $stored);

        $application = new Application(CARDANOPRESS_FILE);
        $admin = $this->accessible(new ReflectionProperty(Application::class, 'admin'))->getValue($application);

        foreach (['blockfrostFields', 'poolDelegationFields'] as $method) {
            $this->accessible(new ReflectionMethod(Admin::class, $method))->invoke($admin);
        }

        (new AdminAction())->setupHooks();
    }

    /**
     * @param array<string, string> $poolIds
     * @return array<string, mixed>
     */
    private function posted(array $poolIds): array
    {
        return [
            'blockfrost_project_id' => ['mainnet' => 'mainnetKey', 'testnet' => 'testnetKey'],
            'delegation_pool_id' => $poolIds,
        ];
    }

    public function test_saving_blank_pool_ids_requests_nothing(): void
    {
        $blank = ['mainnet' => '', 'testnet' => ''];
        $this->settingsPage($this->posted($blank));

        update_option(Admin::OPTION_KEY, $this->posted($blank));

        $this->assertSame([], $this->requested);
    }

    public function test_loading_the_page_with_blank_pool_ids_requests_nothing(): void
    {
        $this->settingsPage($this->posted(['mainnet' => '', 'testnet' => '']));

        do_action('themeplate_page_' . Admin::OPTION_KEY . '_load');

        $this->assertSame([], $this->requested);
    }

    public function test_saving_one_pool_id_requests_only_that_pool(): void
    {
        $this->settingsPage($this->posted(['mainnet' => '', 'testnet' => '']));

        update_option(Admin::OPTION_KEY, $this->posted(['mainnet' => self::POOL_ID, 'testnet' => '']));

        $this->assertSame(['/api/v0/pools/' . self::POOL_ID . '/metadata'], $this->requested);
    }

    /** @return array<string, mixed> */
    private function storedWithPoolData(): array
    {
        return $this->posted(['mainnet' => self::POOL_ID, 'testnet' => self::OTHER_POOL_ID]) + [
            'delegation_pool_data' => [
                'mainnet' => ['pool_id' => self::POOL_ID, 'ticker' => 'MAIN'],
                'testnet' => ['pool_id' => self::OTHER_POOL_ID, 'ticker' => 'TEST'],
            ],
        ];
    }

    public function test_saving_unchanged_pool_ids_keeps_the_stored_pool_data(): void
    {
        $stored = $this->storedWithPoolData();
        $this->settingsPage($stored);

        update_option(Admin::OPTION_KEY, $this->posted($stored['delegation_pool_id']));

        $this->assertSame([], $this->requested);
        $this->assertSame($stored['delegation_pool_data'], get_option(Admin::OPTION_KEY)['delegation_pool_data']);
    }

    public function test_saving_a_changed_pool_id_looks_the_pools_up(): void
    {
        $this->settingsPage($this->storedWithPoolData());

        $changed = ['mainnet' => self::OTHER_POOL_ID, 'testnet' => self::OTHER_POOL_ID];

        update_option(Admin::OPTION_KEY, $this->posted($changed));

        $this->assertContains('/api/v0/pools/' . self::OTHER_POOL_ID . '/metadata', $this->requested);
    }

    public function test_saving_a_changed_api_key_looks_the_pools_up_with_it(): void
    {
        $stored = $this->storedWithPoolData();
        $this->settingsPage($stored);

        $posted = $this->posted($stored['delegation_pool_id']);
        $posted['blockfrost_project_id']['testnet'] = 'newTestnetKey';

        update_option(Admin::OPTION_KEY, $posted);

        $this->assertNotSame([], $this->requested);
        $this->assertSame(['newTestnetKey'], array_values(array_unique($this->testnetKeys)));
    }

    /** @return array<string, mixed> Both pool IDs set, with pool data stored for mainnet only. */
    private function storedWithoutTestnetPoolData(): array
    {
        $stored = $this->storedWithPoolData();

        unset($stored['delegation_pool_data']['testnet']);

        return $stored;
    }

    private function loadThePage(): void
    {
        do_action('themeplate_page_' . Admin::OPTION_KEY . '_load');
    }

    public function test_loading_the_page_skips_a_pool_without_an_api_key(): void
    {
        $stored = $this->storedWithoutTestnetPoolData();
        $stored['blockfrost_project_id']['testnet'] = '';
        $this->settingsPage($stored);
        Blockfrost::useProjectIds('mainnetKey', '');

        $this->loadThePage();

        $this->assertSame([], $this->requested);
    }

    public function test_loading_the_page_looks_up_only_the_pool_without_data(): void
    {
        $this->settingsPage($this->storedWithoutTestnetPoolData());

        $this->loadThePage();

        $this->assertSame(['/api/v0/pools/' . self::OTHER_POOL_ID . '/metadata'], $this->requested);
    }

    public function test_loading_the_page_again_after_a_failed_lookup_requests_nothing(): void
    {
        $this->settingsPage($this->storedWithoutTestnetPoolData());
        $this->loadThePage();
        $this->requested = [];

        $this->loadThePage();

        $this->assertSame([], $this->requested);
    }

    public function test_loading_the_page_retries_a_failed_lookup_once_the_retry_window_ends(): void
    {
        $this->settingsPage($this->storedWithoutTestnetPoolData());
        $this->loadThePage();
        $this->requested = [];
        delete_transient(AdminAction::POOL_RETRY_KEY);

        $this->loadThePage();

        $this->assertSame(['/api/v0/pools/' . self::OTHER_POOL_ID . '/metadata'], $this->requested);
    }

    public function test_saving_a_changed_pool_id_after_a_failed_lookup_looks_it_up(): void
    {
        $this->settingsPage($this->storedWithoutTestnetPoolData());
        $this->loadThePage();
        $this->requested = [];

        $newPoolId = 'pool1m7y2gakwewqyaz05tvmqqwvl2h4jj2qxtknkzew0dhtuwuupreq';

        update_option(Admin::OPTION_KEY, $this->posted(['mainnet' => self::POOL_ID, 'testnet' => $newPoolId]));

        $this->assertContains('/api/v0/pools/' . $newPoolId . '/metadata', $this->requested);
    }

    public function test_loading_the_page_without_pool_data_looks_each_pool_up_once(): void
    {
        $this->settingsPage($this->posted(['mainnet' => self::POOL_ID, 'testnet' => self::OTHER_POOL_ID]));

        $this->loadThePage();

        $this->assertSame(
            ['/api/v0/pools/' . self::POOL_ID . '/metadata', '/api/v0/pools/' . self::OTHER_POOL_ID . '/metadata'],
            $this->requested
        );
    }

    public function test_saving_unchanged_pool_ids_after_a_failed_lookup_requests_nothing(): void
    {
        $posted = $this->posted(['mainnet' => self::POOL_ID, 'testnet' => self::OTHER_POOL_ID]);
        $this->settingsPage($posted);
        $this->loadThePage();
        $this->requested = [];

        update_option(Admin::OPTION_KEY, $posted);

        $this->assertSame([], $this->requested);
    }
}
