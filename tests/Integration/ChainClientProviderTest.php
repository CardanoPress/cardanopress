<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\TestHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use Tests\LoadDependencies;
use WP_UnitTestCase;

/**
 * Requests through ChainSettings::client(), answered by a MockHandler, for each Chain Provider.
 */
class ChainClientProviderTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const KEYS = [
        'blockfrost' => ['mainnet' => 'mainnetProjectKey', 'testnet' => 'preprodProjectKey'],
        'demeter' => ['mainnet' => 'blockfrostMainnetKey', 'testnet' => 'blockfrostPreprodKey'],
    ];
    private const HOSTS = [
        'blockfrost' => ['mainnet' => 'cardano-mainnet.blockfrost.io', 'testnet' => 'cardano-preprod.blockfrost.io'],
        'demeter' => [
            'mainnet' => 'cardano-mainnet.blockfrost-m1.dmtr.host',
            'testnet' => 'cardano-preprod.blockfrost-m1.dmtr.host',
        ],
    ];
    private const HEADERS = [
        'blockfrost' => 'project_id',
        'demeter' => 'dmtr-api-key',
    ];
    private const POOL_ID = 'pool1pu5jlj4q9w9jlxeu370a3c9myx47md5j5m2str0naunn2q3lkdy';

    /** @var RequestInterface[] The requests that reached the MockHandler, in order. */
    private array $history = [];
    private TestHandler $log;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        $this->history = [];
        $this->log = new TestHandler();
    }

    /** @return array<string, mixed> */
    private function option(string $provider): array
    {
        $keys = self::KEYS[$provider];

        if ('blockfrost' === $provider) {
            return ['blockfrost_project_id' => $keys];
        }

        return [
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['mainnet' => $keys['mainnet'], 'preprod' => $keys['testnet']],
        ];
    }

    /** @param Response[] $responses */
    private function blockfrost(string $provider, string $network, array $responses, int $maxRetries = 0): Blockfrost
    {
        // A bare stack: the client's own stack turns errors into exceptions after its retry middleware.
        $stack = new HandlerStack(new MockHandler($responses));
        $history = &$this->history;
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$history) {
            $history[] = $request;

            return $request;
        }));

        $blockfrost = new Blockfrost($network, new Logger('blockfrost', [$this->log]));
        $blockfrost->setClient(
            ChainSettings::fromOption($this->option($provider))->client($network, $stack, $maxRetries)
        );

        return $blockfrost;
    }

    private function request(int $index = 0): RequestInterface
    {
        $this->assertArrayHasKey($index, $this->history);

        return $this->history[$index];
    }

    private function assertLogHoldsNoApiKey(string $provider): void
    {
        $this->assertNotEmpty($this->log->getRecords());

        foreach ($this->log->getRecords() as $record) {
            foreach (self::KEYS[$provider] as $key) {
                $this->assertStringNotContainsString($key, (string) json_encode($record));
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public function for_provider_and_network(): array
    {
        return [
            'blockfrost mainnet' => ['blockfrost', 'mainnet'],
            'blockfrost testnet' => ['blockfrost', 'testnet'],
            'demeter mainnet' => ['demeter', 'mainnet'],
            'demeter testnet' => ['demeter', 'testnet'],
        ];
    }

    /** @dataProvider for_provider_and_network */
    public function test_request_goes_to_the_network_with_its_api_key(string $provider, string $network): void
    {
        $this->blockfrost($provider, $network, [new Response(200, [], '{"epoch": 500}')])->getEpochsLatest();

        $request = $this->request();
        $other = 'blockfrost' === $provider ? 'demeter' : 'blockfrost';

        $this->assertSame(self::HOSTS[$provider][$network], $request->getUri()->getHost());
        $this->assertSame('/api/v0/epochs/latest', $request->getUri()->getPath());
        $this->assertSame(self::KEYS[$provider][$network], $request->getHeaderLine(self::HEADERS[$provider]));
        $this->assertFalse($request->hasHeader(self::HEADERS[$other]));
    }

    /** @return array<string, array{string}> */
    public function for_provider(): array
    {
        return [
            'blockfrost' => ['blockfrost'],
            'demeter' => ['demeter'],
        ];
    }

    /** @dataProvider for_provider */
    public function test_a_success_reaches_the_caller(string $provider): void
    {
        $body = ['pool_id' => self::POOL_ID, 'live_stake' => '6900000000', 'live_delegators' => 127];

        $info = $this->blockfrost($provider, 'mainnet', [new Response(200, [], (string) json_encode($body))])
            ->getPoolInfo(self::POOL_ID);

        $this->assertSame($body, $info);
    }

    /** An invalid key gets a 401 with an empty body. */
    public function test_an_empty_unauthorized_response(): void
    {
        foreach (array_keys(self::KEYS) as $provider) {
            $blockfrost = $this->blockfrost($provider, 'mainnet', [new Response(401, [], '')]);

            $this->assertSame([], $blockfrost->getPoolInfo(self::POOL_ID), $provider);
            $this->assertSame(401, $blockfrost->lastStatus(), $provider);
            $this->assertSame('HTTP 401 Unauthorized', $blockfrost->getResponse('error'), $provider);
            $this->assertLogHoldsNoApiKey($provider);
        }
    }

    /** A rate limit comes without a body or a Retry-After header. */
    public function test_an_empty_rate_limit_without_retries(): void
    {
        foreach (array_keys(self::KEYS) as $provider) {
            $this->history = [];
            $blockfrost = $this->blockfrost($provider, 'mainnet', [new Response(429, [], '')]);

            $this->assertSame([], $blockfrost->getPoolInfo(self::POOL_ID), $provider);
            $this->assertSame(429, $blockfrost->lastStatus(), $provider);
            $this->assertCount(1, $this->history, $provider);
            $this->assertLogHoldsNoApiKey($provider);
        }
    }

    /** @dataProvider for_provider */
    public function test_an_empty_rate_limit_is_retried(string $provider): void
    {
        $body = ['pool_id' => self::POOL_ID];
        $blockfrost = $this->blockfrost(
            $provider,
            'mainnet',
            [new Response(429, [], ''), new Response(200, [], (string) json_encode($body))],
            1
        );

        $this->assertSame($body, $blockfrost->getPoolInfo(self::POOL_ID));
        $this->assertCount(2, $this->history);
    }

    /** @dataProvider for_provider */
    public function test_a_side_without_an_api_key_sends_nothing(string $provider): void
    {
        $option = $this->option($provider);
        unset($option['blockfrost_project_id']['testnet'], $option['demeter_api_key']['preprod']);
        update_option(Admin::OPTION_KEY, $option);

        $blockfrost = new Blockfrost('testnet', new Logger('blockfrost', [$this->log]));

        $this->assertSame([], $blockfrost->getPoolInfo(self::POOL_ID));
        $this->assertSame(401, $blockfrost->lastStatus());
    }
}
