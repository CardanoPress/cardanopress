<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Actions\AdminAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Installer;
use ReflectionMethod;
use ReflectionProperty;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;

/**
 * After a save, each API Key that changed is checked against the Network it was saved for, through /genesis.
 */
class ApiKeyCheckTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const MAGIC = ['mainnet' => 764824073, 'preprod' => 1, 'preview' => 2];

    /** @var array<string, callable(RequestInterface): PromiseInterface> API Key => its answer. */
    private array $answers = [];
    /** @var string[] The host and the API Key of each request, in order. */
    private array $requests = [];
    /** @var array<int, array<string, mixed>> The options of each request, in order. */
    private array $options = [];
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

        $this->answers = [];
        $this->requests = [];
        $this->options = [];
        /** @var array<string, callable(RequestInterface): PromiseInterface> $answers */
        $answers = &$this->answers;
        $requests = &$this->requests;
        $options = &$this->options;

        ChainSettings::useHandler(
            static function (RequestInterface $request, array $sent) use (&$answers, &$requests, &$options) {
                $key = $request->getHeaderLine('project_id') . $request->getHeaderLine('dmtr-api-key');
                $requests[] = $request->getUri()->getHost() . $request->getUri()->getPath() . ' ' . $key;
                $options[] = $sent;
                $answer = $answers[$key] ?? null;

                return null === $answer ? Create::promiseFor(new Response(404, [], '{}')) : $answer($request);
            }
        );

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function tear_down(): void
    {
        OfflineChain::register();

        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    /** Registers the fields the save sanitizes against, then hooks the actions. */
    private function settingsPage(): void
    {
        $application = new Application(CARDANOPRESS_FILE);
        $admin = (new ReflectionProperty(Application::class, 'admin'))->getValue($application);

        foreach (['testnetNetworkFields', 'demeterFields'] as $method) {
            (new ReflectionMethod(Admin::class, $method))->invoke($admin);
        }

        (new AdminAction())->setupHooks();
    }

    private function answersGenesis(string $apiKey, string $network): void
    {
        $this->answers[$apiKey] = static function () use ($network): PromiseInterface {
            $body = ['network_magic' => self::MAGIC[$network], 'system_start' => 1506203091];

            return Create::promiseFor(new Response(200, [], (string) json_encode($body)));
        };
    }

    /** @return string[] */
    private function warnings(): array
    {
        $warnings = get_transient(AdminAction::KEY_WARNINGS_PREFIX . get_current_user_id());

        return is_array($warnings) ? $warnings : [];
    }

    /**
     * @param array<string, string> $keys
     * @return array<string, mixed>
     */
    private function demeter(array $keys, string $testnet = 'preprod'): array
    {
        return [
            'chain_provider' => 'demeter',
            'chain_testnet' => $testnet,
            'demeter_api_key' => $keys + ['mainnet' => '', 'preprod' => '', 'preview' => ''],
        ];
    }

    public function test_a_key_for_its_own_network_raises_no_warning(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answersGenesis('blockfrostMainnetKey', 'mainnet');

        update_option(Admin::OPTION_KEY, $this->demeter(['mainnet' => 'blockfrostMainnetKey']));

        $this->assertSame(
            ['cardano-mainnet.blockfrost-m1.dmtr.host/api/v0/genesis blockfrostMainnetKey'],
            $this->requests
        );
        $this->assertSame(3, $this->options[0]['timeout'] ?? null);
        $this->assertSame(3, $this->options[0]['connect_timeout'] ?? null);
        $this->assertSame([], $this->warnings());
    }

    /** @return array<string, array{string, string, string}> */
    public function for_mismatch(): array
    {
        return [
            'mainnet' => ['mainnet', 'preview', 'The Demeter API Key for Mainnet belongs to Preview.'],
            'preprod' => ['preprod', 'mainnet', 'The Demeter API Key for Preprod belongs to Mainnet.'],
            'preview' => ['preview', 'preprod', 'The Demeter API Key for Preview belongs to Preprod.'],
        ];
    }

    /**
     * A Demeter API Key, not the host, decides which Network answers.
     *
     * @dataProvider for_mismatch
     */
    public function test_a_key_for_another_network_is_named(string $field, string $actual, string $warning): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answersGenesis('blockfrostSomeKey', $actual);

        update_option(Admin::OPTION_KEY, $this->demeter([$field => 'blockfrostSomeKey']));

        $this->assertSame([$warning], $this->warnings());
    }

    public function test_a_rejected_key(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answers['blockfrostBadKey'] = static fn (): PromiseInterface => Create::promiseFor(new Response(403));

        update_option(Admin::OPTION_KEY, $this->demeter(['mainnet' => 'blockfrostBadKey']));

        $this->assertSame(
            ['cardano-mainnet.blockfrost-m1.dmtr.host/api/v0/genesis blockfrostBadKey'],
            $this->requests
        );
        $this->assertSame(['The Demeter API Key for Mainnet was rejected.'], $this->warnings());
    }

    public function test_an_unauthorized_demeter_key(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answers['blockfrostBadKey'] = static fn (): PromiseInterface => Create::promiseFor(new Response(401));

        update_option(Admin::OPTION_KEY, $this->demeter(['preprod' => 'blockfrostBadKey']));

        $this->assertSame(['The Demeter API Key for Preprod was rejected.'], $this->warnings());
    }

    public function test_a_key_that_cannot_be_checked_is_tried_once(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answers['blockfrostSlowKey'] = static function (RequestInterface $request): PromiseInterface {
            return Create::rejectionFor(new ConnectException('Connection timed out', $request));
        };

        update_option(Admin::OPTION_KEY, $this->demeter(['mainnet' => 'blockfrostSlowKey']));

        $this->assertCount(1, $this->requests);
        $this->assertSame(['The Demeter API Key for Mainnet could not be checked.'], $this->warnings());
    }

    /** A key check that fails to connect stops every later key check and read in the same request. */
    public function test_a_key_that_cannot_be_checked_stops_later_checks(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answers['blockfrostSlowKey'] = static function (RequestInterface $request): PromiseInterface {
            return Create::rejectionFor(new ConnectException('Connection timed out', $request));
        };
        $this->answersGenesis('blockfrostPreprodKey', 'preprod');

        update_option(
            Admin::OPTION_KEY,
            $this->demeter(['mainnet' => 'blockfrostSlowKey', 'preprod' => 'blockfrostPreprodKey'])
        );

        $this->assertSame(
            ['cardano-mainnet.blockfrost-m1.dmtr.host/api/v0/genesis blockfrostSlowKey'],
            $this->requests
        );
        $this->assertSame(
            [
                'The Demeter API Key for Mainnet could not be checked.',
                'The Demeter API Key for Preprod could not be checked.',
            ],
            $this->warnings()
        );

        $read = ChainSettings::current()->client('testnet')->request('GET', 'genesis');

        $this->assertSame(500, $read['status_code']);
        $this->assertCount(1, $this->requests);
    }

    public function test_an_unchanged_key_is_not_checked_again(): void
    {
        $this->settingsPage();
        $saved = $this->demeter(['mainnet' => 'blockfrostMainnetKey']);
        update_option(Admin::OPTION_KEY, $saved);
        $this->requests = [];

        $saved['chain_testnet'] = 'preview';
        update_option(Admin::OPTION_KEY, $saved);

        $this->assertSame([], $this->requests);
    }

    /** A site's first save adds the option, which runs no update hook. */
    public function test_the_first_save_is_checked(): void
    {
        $this->settingsPage();
        delete_option(Admin::OPTION_KEY);
        $this->answersGenesis('blockfrostSomeKey', 'mainnet');

        update_option(Admin::OPTION_KEY, $this->demeter(['preprod' => 'blockfrostSomeKey']));

        $this->assertSame(
            ['cardano-preprod.blockfrost-m1.dmtr.host/api/v0/genesis blockfrostSomeKey'],
            $this->requests
        );
        $this->assertSame(['The Demeter API Key for Preprod belongs to Mainnet.'], $this->warnings());
    }

    public function test_a_key_for_the_testnet_network_not_chosen_is_checked(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([], 'preprod'));
        $this->answersGenesis('blockfrostSomeKey', 'preprod');

        update_option(Admin::OPTION_KEY, $this->demeter(['preview' => 'blockfrostSomeKey'], 'preprod'));

        $this->assertSame(['The Demeter API Key for Preview belongs to Preprod.'], $this->warnings());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_saved_before(): array
    {
        return [
            'nothing saved' => [['blockfrost_project_id' => ['mainnet' => '', 'testnet' => '']]],
            'demeter keys saved' => [$this->demeter(['preview' => 'blockfrostPreviewKey'], '')],
        ];
    }

    /**
     * @dataProvider for_saved_before
     * @param array<string, mixed> $saved
     */
    public function test_a_changed_blockfrost_project_id_is_not_checked(array $saved): void
    {
        $this->settingsPage();
        $this->answersGenesis('blockfrostPreviewKey', 'preview');
        update_option(Admin::OPTION_KEY, $saved);
        $this->requests = [];

        $saved['blockfrost_project_id'] = ['mainnet' => 'mainnetKey', 'testnet' => 'preprodKey'];
        update_option(Admin::OPTION_KEY, $saved);

        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->warnings());
    }

    public function test_only_the_demeter_api_key_saved_beside_a_project_id_is_checked(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answersGenesis('blockfrostPreprodKey', 'preprod');

        update_option(
            Admin::OPTION_KEY,
            $this->demeter(['preprod' => 'blockfrostPreprodKey'])
                + ['blockfrost_project_id' => ['mainnet' => 'mainnetKey', 'testnet' => 'preprodKey']]
        );

        $this->assertSame(
            ['cardano-preprod.blockfrost-m1.dmtr.host/api/v0/genesis blockfrostPreprodKey'],
            $this->requests
        );
        $this->assertSame([], $this->warnings());
    }

    private function notice(string $screen): string
    {
        set_current_screen($screen);

        $installer = new Installer(new Application(CARDANOPRESS_FILE));

        ob_start();
        $installer->noticeApiKeyWarnings();

        return (string) ob_get_clean();
    }

    public function test_the_warning_shows_once_after_the_save(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        $this->answersGenesis('blockfrostSomeKey', 'mainnet');

        update_option(Admin::OPTION_KEY, $this->demeter(['preprod' => 'blockfrostSomeKey']));

        $this->assertSame([], get_settings_errors());
        $this->assertSame('', $this->notice('edit-post'));

        $notice = $this->notice('toplevel_page_' . Admin::OPTION_KEY);

        $this->assertStringContainsString('The Demeter API Key for Preprod belongs to Mainnet.', $notice);
        $this->assertStringContainsString('is-dismissible', $notice);
        $this->assertSame('', $this->notice('toplevel_page_' . Admin::OPTION_KEY));
    }

    public function test_the_warning_shows_on_the_dashboard(): void
    {
        set_transient(AdminAction::KEY_WARNINGS_PREFIX . get_current_user_id(), ['A <b>warning</b>.'], HOUR_IN_SECONDS);

        $notice = $this->notice('dashboard');

        $this->assertStringContainsString('A &lt;b&gt;warning&lt;/b&gt;.', $notice);
    }

    public function test_a_save_without_a_user_checks_nothing(): void
    {
        $this->settingsPage();
        update_option(Admin::OPTION_KEY, $this->demeter([]));
        wp_set_current_user(0);

        update_option(Admin::OPTION_KEY, $this->demeter(['mainnet' => 'blockfrostMainnetKey']));

        $this->assertSame([], $this->requests);
    }
}
