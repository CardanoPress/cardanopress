<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Logger;
use Tests\LoadDependencies;
use PBWebDev\CardanoPress\Blockfrost;
use PHPUnit\Framework\TestCase;

class BlockfrostTest extends TestCase
{
    use LoadDependencies;

    protected Blockfrost $blockfrost;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        $this->blockfrost = new Blockfrost('testnet', new Logger('blockfrost'));
    }

    /** @param array<int, Response> $responses */
    protected function mockResponses(array $responses): void
    {
        $mock = new MockHandler($responses);
        $handler = HandlerStack::create($mock);
        $client = new BlockfrostClient('tester', $handler);

        $this->blockfrost->setClient($client);
    }

    /** @param array<string, mixed> $body */
    protected function createResponse(int $status, array $body = []): Response
    {
        return new Response($status, [], (string) json_encode($body));
    }

    /** @return array<int, array<string, mixed>> */
    protected function captureRequests(string $method, string $input): array
    {
        $container = [];
        $history = Middleware::history($container);
        $mock = new MockHandler([
            $this->createResponse(200),
            $this->createResponse(200),
            $this->createResponse(200),
            $this->createResponse(200),
        ]);
        $handler = HandlerStack::create($mock);
        $handler->push($history);

        $this->blockfrost->setClient(new BlockfrostClient('tester', $handler));
        $this->blockfrost->$method($input);

        return is_array($container) ? $container : [];
    }

    /** @return array<string, array{string, string, string}> */
    public function for_path_encoding(): array
    {
        return [
            'getAddressDetails' => [
                'getAddressDetails', 'addr1test/../../secret', 'addresses/addr1test%2F..%2F..%2Fsecret',
            ],
            'getAccountDetails' => [
                'getAccountDetails', 'stake1test/../../secret', 'accounts/stake1test%2F..%2F..%2Fsecret',
            ],
            'getPoolInfo' => ['getPoolInfo', 'pool1test?q=1', 'pools/pool1test%3Fq%3D1'],
            'specificAsset' => ['specificAsset', 'asset#frag', 'assets/asset%23frag'],
        ];
    }

    /** @dataProvider for_path_encoding */
    public function test_path_encoding(string $method, string $input, string $expectedSubstring): void
    {
        $container = $this->captureRequests($method, $input);

        $this->assertNotEmpty($container);
        $uri = (string) $container[0]['request']->getUri();
        $this->assertStringContainsString($expectedSubstring, $uri);
    }

    public function test_clean_bech32_not_double_encoded(): void
    {
        $clean = 'stake1uyehkck0lajq8gr28t9uxnuvgcqrc6070x3k9r8048z8y5gh6ffgw';
        $container = $this->captureRequests('getAccountDetails', $clean);

        $uri = (string) $container[0]['request']->getUri();
        $this->assertStringContainsString('accounts/' . $clean, $uri);
        $this->assertStringNotContainsString('%', $uri);
    }

    public function test_successful_protocol_parameters(): void
    {
        $expected = [
            'minFeeA' => 44,
            'minFeeB' => 155381,
            'minUtxo' => 1000000,
            'poolDeposit' => 500000000,
            'keyDeposit' => 2000000,
            'maxValSize' => 5000,
            'maxTxSize' => 16384,
            'coinsPerUtxoSize' => 34482,
            'priceMem' => 0.0577,
            'priceStep' => 0.0000721,
            'collateralPercentage' => 150,
            'maxCollateralInputs' => 3,
            'slot' => 412162133,
        ];

        $this->mockResponses([
            $this->createResponse(200, [
                'epoch' => 425,
                'slot' => $expected['slot'],
            ]),
            $this->createResponse(200, [
                'min_fee_a' => $expected['minFeeA'],
                'min_fee_b' => $expected['minFeeB'],
                'min_utxo' => $expected['minUtxo'],
                'pool_deposit' => $expected['poolDeposit'],
                'key_deposit' => $expected['keyDeposit'],
                'max_val_size' => $expected['maxValSize'],
                'max_tx_size' => $expected['maxTxSize'],
                'coins_per_utxo_size' => $expected['coinsPerUtxoSize'],
                'price_mem' => $expected['priceMem'],
                'price_step' => $expected['priceStep'],
                'collateral_percent' => $expected['collateralPercentage'],
                'max_collateral_inputs' => $expected['maxCollateralInputs'],
            ]),
        ]);

        $response = $this->blockfrost->protocolParameters();

        $this->assertSame($expected, $response);
    }

    public function test_pool_info_keeps_stake_amounts_as_strings(): void
    {
        $this->mockResponses([
            $this->createResponse(200, [
                'pool_id' => 'pool1pu5jlj4q9w9jlxeu370a3c9myx47md5j5m2str0naunn2q3lkdy',
                'hex' => '0f292fcaa02b8b2f9b3c8f9fd8e0bb21abedb692a6d5058df3ef2735',
                'vrf_key' => '0b5245f9934ec2151116fb8ec00f35fd00e0aa3b075c4ed12cce440f999d8233',
                'blocks_minted' => 69,
                'blocks_epoch' => 4,
                'live_stake' => '6900000000',
                'live_size' => 0.42,
                'live_saturation' => 0.93,
                'live_delegators' => 127,
                'active_stake' => '4200000000',
                'active_size' => 0.43,
                'declared_pledge' => '5000000000',
                'live_pledge' => '5000000001',
                'margin_cost' => 0.05,
                'fixed_cost' => '340000000',
                'reward_account' => 'stake1uxkptsa4lkr55jleztw43t37vgdn88l6ghclfwuxld2eykgpgvg3f',
                'owners' => ['stake1u98nnlkvkk23vtvf9273uq7cph5ww6u2yq2389psuqet90sv4xv9v'],
                'registration' => ['9f83e5484f543e05b52e99988272a31da373f3aab4c064c76db96643a355d9dc'],
                'retirement' => [],
            ]),
        ]);

        $expected = [
            'live_stake' => '6900000000',
            'active_stake' => '4200000000',
            'declared_pledge' => '5000000000',
            'live_pledge' => '5000000001',
            'fixed_cost' => '340000000',
        ];

        $info = $this->blockfrost->getPoolInfo('pool1pu5jlj4q9w9jlxeu370a3c9myx47md5j5m2str0naunn2q3lkdy');

        $this->assertSame($expected, array_intersect_key($info, $expected));
    }

    /** A Chain Provider can send the delegator count as a float. */
    public function test_pool_info_counts_live_delegators_as_an_int(): void
    {
        $this->mockResponses([
            new Response(200, [], '{"pool_id":"pool1test","live_delegators":133.0}'),
        ]);

        $info = $this->blockfrost->getPoolInfo('pool1test');

        $this->assertSame(133, $info['live_delegators'] ?? null);
    }

    public function test_failed_protocol_parameters(): void
    {
        $expected = [
            'status_code' => 400,
            'data' => [],
            'error' => [
                'error' => 'Bad Request',
                'message' => 'Backend did not understand your request.',
            ],
        ];

        $this->mockResponses([
            $this->createResponse($expected['status_code'], $expected['error']),
        ]);

        $response = $this->blockfrost->protocolParameters();
        $actual = $this->blockfrost->getResponse();

        $this->assertSame([], $response);
        $this->assertSame($expected['status_code'], $actual['status_code']);
        $this->assertSame($expected['data'], $actual['data']);
        $this->assertSame($expected['error'], $actual['error']);
    }
}
