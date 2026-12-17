<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Helpers\WalletHelper;
use PBWebDev\CardanoPress\Actions\CoreAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use ReflectionProperty;
use Tests\LoadDependencies;
use WP_UnitTestCase;

/**
 * The framework asks the site for its Testnet Network through a filter, to link testnet wallets to the
 * matching Cardanoscan explorer.
 */
class TestnetNetworkTest extends WP_UnitTestCase
{
    use LoadDependencies;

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

        new Application(CARDANOPRESS_FILE);
        (new CoreAction())->setupHooks();
    }

    public function tear_down(): void
    {
        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function for_saved_settings(): array
    {
        return [
            'preview chosen' => [['chain_provider' => 'demeter', 'chain_testnet' => 'preview'], 'preview'],
            'preprod chosen' => [['chain_provider' => 'demeter', 'chain_testnet' => 'preprod'], 'preprod'],
            'preview from a Blockfrost Project ID' => [
                ['blockfrost_project_id' => ['mainnet' => '', 'testnet' => 'previewSMOKEKEY']],
                'preview',
            ],
            'preview from the only Demeter testnet API Key' => [
                ['demeter_api_key' => ['mainnet' => '', 'preprod' => '', 'preview' => 'previewKey']],
                'preview',
            ],
        ];
    }

    /**
     * @dataProvider for_saved_settings
     * @param array<string, mixed> $saved
     */
    public function test_the_filter_answers_the_resolved_testnet_network(array $saved, string $expected): void
    {
        update_option(Admin::OPTION_KEY, $saved);

        $this->assertSame($expected, apply_filters('cardanopress_testnet_network', 'preprod'));
    }

    public function test_the_filter_keeps_the_framework_default_when_nothing_is_saved(): void
    {
        delete_option(Admin::OPTION_KEY);

        $this->assertSame('preprod', apply_filters('cardanopress_testnet_network', 'preprod'));
        $this->assertSame('unresolved', apply_filters('cardanopress_testnet_network', 'unresolved'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function for_cardanoscan_links(): array
    {
        return [
            'preview chosen' => [
                ['chain_provider' => 'demeter', 'chain_testnet' => 'preview'],
                'https://preview.cardanoscan.io/transaction/abc',
            ],
            'preprod chosen' => [
                ['chain_provider' => 'demeter', 'chain_testnet' => 'preprod'],
                'https://preprod.cardanoscan.io/transaction/abc',
            ],
            'preview from the only Demeter testnet API Key' => [
                ['demeter_api_key' => ['mainnet' => '', 'preprod' => '', 'preview' => 'previewKey']],
                'https://preview.cardanoscan.io/transaction/abc',
            ],
            'nothing saved' => [[], 'https://preprod.cardanoscan.io/transaction/abc'],
        ];
    }

    /**
     * @dataProvider for_cardanoscan_links
     * @param array<string, mixed> $saved
     */
    public function test_a_testnet_wallet_links_to_its_network_explorer(array $saved, string $expected): void
    {
        update_option(Admin::OPTION_KEY, $saved);

        $this->assertSame($expected, WalletHelper::getCardanoscanLink('testnet', 'transaction/abc'));
        $this->assertSame(
            'https://cardanoscan.io/transaction/abc',
            WalletHelper::getCardanoscanLink('mainnet', 'transaction/abc')
        );
    }
}
