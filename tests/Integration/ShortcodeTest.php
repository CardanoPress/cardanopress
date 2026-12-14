<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\NullHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Shortcode;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;

class ShortcodeTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    /** @return array<string, array{string, bool}> */
    public function for_user_profile_method(): array
    {
        return [
            'allowed: connectedNetwork' => ['connectedNetwork', true],
            'allowed: connectedWallet' => ['connectedWallet', true],
            'allowed: connectedStake' => ['connectedStake', true],
            'allowed: isConnected' => ['isConnected', true],
            'allowed: storedHandles' => ['storedHandles', true],
            'allowed: getFavoriteHandle' => ['getFavoriteHandle', true],
            'allowed: getTrimmedAddress' => ['getTrimmedAddress', true],
            'allowed: getAccountInfo' => ['getAccountInfo', true],
            'allowed: storedAssets' => ['storedAssets', true],
            'allowed: allTransactions' => ['allTransactions', true],
            'blocked: addRole' => ['addRole', false],
            'blocked: removeRole' => ['removeRole', false],
            'blocked: saveHandles' => ['saveHandles', false],
            'blocked: saveNetwork' => ['saveNetwork', false],
            'blocked: saveWallet' => ['saveWallet', false],
            'blocked: dismissNotice' => ['dismissNotice', false],
            'blocked: setUserAuth' => ['setUserAuth', false],
            'blocked: unsetUserAuth' => ['unsetUserAuth', false],
            'blocked: __construct' => ['__construct', false],
            'blocked: nonexistent' => ['nonexistent', false],
        ];
    }

    /** @dataProvider for_user_profile_method */
    public function test_user_profile_method_dispatch(string $method, bool $allowed): void
    {
        if ($allowed) {
            $this->expectNotToPerformAssertions();
            return;
        }

        $shortcode = (new \ReflectionClass(Shortcode::class))->newInstanceWithoutConstructor();
        $output = $shortcode->doUserProfile(['method' => $method]);

        $this->assertSame('', $output);
    }

    /** A site that moves its testnet side to another Network shows that Network's balance at once. */
    public function test_wallet_balance_is_cached_per_network(): void
    {
        $address = 'addr_test1qptest';
        $hosts = [];
        $balances = [
            'cardano-preprod.blockfrost-m1.dmtr.host' => '1000000',
            'cardano-preview.blockfrost-m1.dmtr.host' => '2000000',
        ];
        $settings = [
            'chain_provider' => 'demeter',
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['mainnet' => '', 'preprod' => 'preprodKey', 'preview' => 'previewKey'],
        ];

        $answer = static function (RequestInterface $request) use (&$hosts, $balances): PromiseInterface {
            $host = $request->getUri()->getHost();
            $hosts[] = $host;
            $body = ['amount' => [['unit' => 'lovelace', 'quantity' => $balances[$host] ?? '0']]];

            return Create::promiseFor(new Response(200, [], (string) json_encode($body)));
        };

        ChainSettings::useHandler($answer);

        add_action('cardanopress_blockfrost_init', static function (Blockfrost $blockfrost): void {
            $blockfrost->useLogger(new Logger('test', [new NullHandler()]));
        });

        try {
            $shortcode = (new \ReflectionClass(Shortcode::class))->newInstanceWithoutConstructor();

            update_option(Admin::OPTION_KEY, $settings);
            $this->assertSame('1000000', $shortcode->doWalletBalance(['address' => $address]));

            update_option(Admin::OPTION_KEY, ['chain_testnet' => 'preview'] + $settings);
            $this->assertSame('2000000', $shortcode->doWalletBalance(['address' => $address]));
            $this->assertSame(array_keys($balances), $hosts);
        } finally {
            OfflineChain::register();
        }
    }

    /** A mainnet balance cached before the testnet Network setting existed is still read. */
    public function test_mainnet_wallet_balance_keeps_its_cache_entry(): void
    {
        $address = 'addr1qptest';

        update_option(Admin::OPTION_KEY, [
            'chain_provider' => 'demeter',
            'demeter_api_key' => ['mainnet' => 'mainnetKey', 'preprod' => '', 'preview' => ''],
        ]);
        set_transient('cardanopress_balance_' . md5('mainnet|' . $address), '3000000', MINUTE_IN_SECONDS);

        $shortcode = (new \ReflectionClass(Shortcode::class))->newInstanceWithoutConstructor();

        $this->assertSame('3000000', $shortcode->doWalletBalance(['address' => $address]));
    }
}
