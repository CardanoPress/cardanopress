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

    /** @var string[] Chain Provider request paths, in order. */
    private array $requested = [];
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
        $requested = &$this->requested;

        // OfflineHttp sees only WordPress HTTP; the Chain Provider client is Guzzle, so swap it here.
        add_action('cardanopress_blockfrost_init', static function (Blockfrost $blockfrost) use (&$requested): void {
            $blockfrost->useLogger(new Logger('blockfrost', [new NullHandler()]));
            $blockfrost->setClient(new BlockfrostClient('tester', HandlerStack::create(
                static function (RequestInterface $request) use (&$requested) {
                    $requested[] = $request->getUri()->getPath();

                    return Create::promiseFor(new Response(404, [], '{}'));
                }
            )));
        });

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
}
