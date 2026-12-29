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
 * Requests through ChainSettings::client(), answered by a MockHandler.
 */
class ChainClientProviderTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const KEYS = ['mainnet' => 'blockfrostMainnetKey', 'testnet' => 'blockfrostPreprodKey'];
    private const HOSTS = [
        'mainnet' => 'cardano-mainnet.blockfrost-m1.dmtr.host',
        'testnet' => 'cardano-preprod.blockfrost-m1.dmtr.host',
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

    /**
     * Demeter API Keys, saved beside a Blockfrost Chain Provider and Project IDs that are ignored.
     *
     * @return array<string, mixed>
     */
    private function option(): array
    {
        return [
            'chain_provider' => 'blockfrost',
            'chain_testnet' => 'preprod',
            'blockfrost_project_id' => ['mainnet' => 'mainnetProjectKey', 'testnet' => 'preprodProjectKey'],
            'demeter_api_key' => ['mainnet' => self::KEYS['mainnet'], 'preprod' => self::KEYS['testnet']],
        ];
    }

    /** @param Response[] $responses */
    private function blockfrost(string $network, array $responses, int $maxRetries = 0): Blockfrost
    {
        // A bare stack: the client's own stack turns errors into exceptions after its retry middleware.
        $stack = new HandlerStack(new MockHandler($responses));
        $history = &$this->history;
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$history) {
            $history[] = $request;

            return $request;
        }));

        $blockfrost = new Blockfrost($network, new Logger('blockfrost', [$this->log]));
        $blockfrost->setClient(ChainSettings::fromOption($this->option())->client($network, $stack, $maxRetries));

        return $blockfrost;
    }

    private function request(int $index = 0): RequestInterface
    {
        $this->assertArrayHasKey($index, $this->history);

        return $this->history[$index];
    }

    private function assertLogHoldsNoApiKey(): void
    {
        $this->assertNotEmpty($this->log->getRecords());

        foreach ($this->log->getRecords() as $record) {
            foreach (self::KEYS as $key) {
                $this->assertStringNotContainsString($key, (string) json_encode($record));
            }
        }
    }

    /** @return array<string, array{string}> */
    public function for_network(): array
    {
        return [
            'mainnet' => ['mainnet'],
            'testnet' => ['testnet'],
        ];
    }

    /** @dataProvider for_network */
    public function test_request_goes_to_demeter_with_the_api_key_of_the_network(string $network): void
    {
        $this->blockfrost($network, [new Response(200, [], '{"epoch": 500}')])->getEpochsLatest();

        $request = $this->request();

        $this->assertSame(self::HOSTS[$network], $request->getUri()->getHost());
        $this->assertSame('/api/v0/epochs/latest', $request->getUri()->getPath());
        $this->assertSame(self::KEYS[$network], $request->getHeaderLine('dmtr-api-key'));
        $this->assertFalse($request->hasHeader('project_id'));
    }

    public function test_a_success_reaches_the_caller(): void
    {
        $body = ['pool_id' => self::POOL_ID, 'live_stake' => '6900000000', 'live_delegators' => 127];

        $info = $this->blockfrost('mainnet', [new Response(200, [], (string) json_encode($body))])
            ->getPoolInfo(self::POOL_ID);

        $this->assertSame($body, $info);
    }

    /** An invalid key gets a 401 with an empty body. */
    public function test_an_empty_unauthorized_response(): void
    {
        $blockfrost = $this->blockfrost('mainnet', [new Response(401, [], '')]);

        $this->assertSame([], $blockfrost->getPoolInfo(self::POOL_ID));
        $this->assertSame(401, $blockfrost->lastStatus());
        $this->assertSame('HTTP 401 Unauthorized', $blockfrost->getResponse('error'));
        $this->assertLogHoldsNoApiKey();
    }

    /** A rate limit comes without a body or a Retry-After header. */
    public function test_an_empty_rate_limit_without_retries(): void
    {
        $blockfrost = $this->blockfrost('mainnet', [new Response(429, [], '')]);

        $this->assertSame([], $blockfrost->getPoolInfo(self::POOL_ID));
        $this->assertSame(429, $blockfrost->lastStatus());
        $this->assertCount(1, $this->history);
        $this->assertLogHoldsNoApiKey();
    }

    public function test_an_empty_rate_limit_is_retried(): void
    {
        $body = ['pool_id' => self::POOL_ID];
        $blockfrost = $this->blockfrost(
            'mainnet',
            [new Response(429, [], ''), new Response(200, [], (string) json_encode($body))],
            1
        );

        $this->assertSame($body, $blockfrost->getPoolInfo(self::POOL_ID));
        $this->assertCount(2, $this->history);
    }

    public function test_a_side_without_a_demeter_api_key_sends_nothing(): void
    {
        $option = $this->option();
        unset($option['demeter_api_key']['preprod']);
        update_option(Admin::OPTION_KEY, $option);

        $blockfrost = new Blockfrost('testnet', new Logger('blockfrost', [$this->log]));

        $this->assertSame([], $blockfrost->getPoolInfo(self::POOL_ID));
        $this->assertSame(401, $blockfrost->lastStatus());
    }
}
