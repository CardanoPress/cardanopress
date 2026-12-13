<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Application;
use Tests\LoadDependencies;
use WP_UnitTestCase;

/**
 * The application caches the profile for the request, so each test runs in a process of its own.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ApplicationTest extends WP_UnitTestCase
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

    /** A plugin loading after CardanoPress may sign the user in once the profile has been read. */
    public function test_user_profile_follows_a_later_sign_in(): void
    {
        $userId = self::factory()->user->create();
        $application = new Application(CARDANOPRESS_FILE);

        wp_set_current_user(0);
        $this->assertSame(0, $application->userProfile()->getData('ID'));

        wp_set_current_user($userId);
        $this->assertSame($userId, $application->userProfile()->getData('ID'));
        $this->assertSame($application->userProfile(), $application->userProfile());
    }

    /** WordPress or another plugin may sign the user out once the profile has been read. */
    public function test_user_profile_follows_a_later_sign_out(): void
    {
        $userId = self::factory()->user->create();
        $application = new Application(CARDANOPRESS_FILE);

        wp_set_current_user($userId);
        $this->assertSame($userId, $application->userProfile()->getData('ID'));

        wp_set_current_user(0);
        $this->assertSame(0, $application->userProfile()->getData('ID'));
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public function for_ready(): array
    {
        return [
            'demeter only' => [['demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey']], true],
            'demeter testnet only' => [
                ['chain_testnet' => 'preview', 'demeter_api_key' => ['preview' => 'blockfrostPreviewKey']],
                true,
            ],
            'blockfrost only' => [['blockfrost_project_id' => ['mainnet' => '', 'testnet' => 'preprodAbc']], true],
            'a blockfrost project id for another network' => [
                ['blockfrost_project_id' => ['mainnet' => 'preprodAbc', 'testnet' => '']],
                false,
            ],
            'empty' => [[], false],
        ];
    }

    /**
     * @dataProvider for_ready
     * @param array<string, mixed> $stored
     */
    public function test_ready(array $stored, bool $expected): void
    {
        update_option('cardanopress', $stored);

        $this->assertSame($expected, (new Application(CARDANOPRESS_FILE))->isReady());
    }

    /** @return array<string, array{string, string, string, string}> */
    public function for_network(): array
    {
        return [
            'a visitor' => ['', 'mainnet', 'MAIN', 'addr1main'],
            'a mainnet wallet' => ['mainnet', 'mainnet', 'MAIN', 'addr1main'],
            'a testnet wallet' => ['testnet', 'testnet', 'TEST', 'addr_test1test'],
            'a saved preview matching the testnet network' => ['preview', 'testnet', 'TEST', 'addr_test1test'],
            'a saved preprod not matching it' => ['preprod', '', '', ''],
        ];
    }

    /**
     * Wallets connected before 1.36.5 can have preprod or preview saved as their network; one that is not
     * the chosen testnet Network gets no pool and no payment address, never the mainnet ones.
     *
     * @dataProvider for_network
     */
    public function test_network(string $connected, string $network, string $ticker, string $address): void
    {
        update_option('cardanopress', [
            'chain_provider' => 'demeter',
            'chain_testnet' => 'preview',
            'demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey', 'preview' => 'blockfrostPreviewKey'],
            'delegation_pool_data' => [
                'mainnet' => ['pool_id' => 'pool1main', 'ticker' => 'MAIN'],
                'testnet' => ['pool_id' => 'pool1test', 'ticker' => 'TEST'],
            ],
            'payment_address' => ['mainnet' => 'addr1main', 'testnet' => 'addr_test1test'],
        ]);

        if ('' !== $connected) {
            $userId = self::factory()->user->create();
            update_user_meta($userId, 'cardanopress_connected_network', $connected);
            wp_set_current_user($userId);
        }

        $application = new Application(CARDANOPRESS_FILE);

        $this->assertSame($network, $application->getNetwork());
        $this->assertSame($ticker, $application->delegationPool()['ticker'] ?? '');
        $this->assertSame($address, $application->paymentAddress());
    }

    public function test_an_unready_testnet_wallet_gets_no_mainnet_pool(): void
    {
        update_option('cardanopress', [
            'demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey'],
            'delegation_pool_data' => ['mainnet' => ['pool_id' => 'pool1main', 'ticker' => 'MAIN']],
        ]);
        $userId = self::factory()->user->create();
        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
        wp_set_current_user($userId);

        $application = new Application(CARDANOPRESS_FILE);

        $this->assertSame('', $application->getNetwork());
        $this->assertSame([], $application->delegationPool());
    }
}
