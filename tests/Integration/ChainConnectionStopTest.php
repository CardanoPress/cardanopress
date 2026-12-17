<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\NullHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;

/**
 * A read that fails to connect is retried once; when the retry fails to connect too, no client the settings
 * build sends anything more in this PHP request.
 */
class ChainConnectionStopTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const STAKE = 'stake1u9jkgpx0c7m8grqvr4tfe8zuvkkfdhcmm7c5qd3w0nkd8ksqq6ysz';

    /** @var array<int, Response|string> What the handler answers, in order: a Response, or 'connect' to fail. */
    private array $answers = [];
    /** @var string[] The path of each request that reached the handler, in order. */
    private array $requests = [];
    /** @var array<int, mixed> The delay option of each request that reached the handler, in order. */
    private array $delays = [];
    /** @var callable(RequestInterface, array<string, mixed>): PromiseInterface */
    private $handler;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        update_option(Admin::OPTION_KEY, [
            'chain_provider' => 'demeter',
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey', 'preprod' => 'blockfrostPreprodKey'],
        ]);

        $this->answers = [];
        $this->requests = [];
        $this->delays = [];
        $this->handler = function (RequestInterface $request, array $options): PromiseInterface {
            $this->requests[] = $request->getUri()->getPath();
            $this->delays[] = $options['delay'] ?? null;
            $answer = array_shift($this->answers) ?? new Response(200, [], '{}');

            if ('connect' === $answer) {
                return Create::rejectionFor(new ConnectException('cURL error 6: Could not resolve host', $request));
            }

            return Create::promiseFor($answer);
        };
        ChainSettings::useHandler($this->handler);
    }

    public function tear_down(): void
    {
        OfflineChain::register();

        parent::tear_down();
    }

    private function blockfrost(string $network = 'mainnet'): Blockfrost
    {
        return new Blockfrost($network, new Logger('blockfrost', [new NullHandler()]));
    }

    public function test_a_read_whose_retry_fails_to_connect_stops_later_reads(): void
    {
        $this->answers = ['connect', 'connect', new Response(200, [], '{"epoch": 500}')];
        $first = $this->blockfrost();

        $this->assertSame([], $first->getAccountDetails(self::STAKE));
        $this->assertSame(500, $first->lastStatus());
        $this->assertStringContainsString('cURL error 6', (string) $first->getResponse('error'));
        $this->assertCount(2, $this->requests);
        $this->assertSame([null, 1000], $this->delays);

        $later = $this->blockfrost('testnet');

        $this->assertSame([], $later->getEpochsLatest());
        $this->assertSame(500, $later->lastStatus());
        $this->assertStringContainsString(
            'could not be reached earlier in this request',
            (string) $later->getResponse('error')
        );
        $this->assertCount(2, $this->requests);
    }

    public function test_a_retry_that_answers_lets_later_reads_through(): void
    {
        $this->answers = ['connect', new Response(200, [], '{"epoch": 500}'), new Response(200, [], '{"epoch": 501}')];

        $this->assertSame(['epoch' => 500], $this->blockfrost()->getEpochsLatest());
        $this->assertSame([null, 1000], $this->delays);
        $this->assertSame(['epoch' => 501], $this->blockfrost()->getEpochsLatest());
        $this->assertCount(3, $this->requests);
    }

    /** A read that already had its one retry for a failed connection is not retried for another. */
    public function test_a_second_failed_connection_in_one_read_is_not_retried(): void
    {
        $this->answers = ['connect', new Response(503), 'connect', new Response(200, [], '{"epoch": 500}')];
        $blockfrost = $this->blockfrost();

        $this->assertSame([], $blockfrost->getEpochsLatest());
        $this->assertSame(500, $blockfrost->lastStatus());
        $this->assertSame([null, 1000, 2000], $this->delays);
    }

    /** @return array<string, array{int}> */
    public function for_backoff(): array
    {
        return [
            'rate limit' => [429],
            'service unavailable' => [503],
        ];
    }

    /** @dataProvider for_backoff */
    public function test_backoff_is_unchanged(int $busy): void
    {
        $this->answers = [new Response($busy), new Response(200, [], '{"epoch": 500}')];

        $this->assertSame(['epoch' => 500], $this->blockfrost()->getEpochsLatest());
        $this->assertSame([null, 1000], $this->delays);
    }

    public function test_a_rate_limit_that_never_lifts_stops_nothing(): void
    {
        $this->answers = array_fill(0, 6, new Response(429));
        $blockfrost = $this->blockfrost();

        $this->assertSame([], $blockfrost->getEpochsLatest());
        $this->assertSame(429, $blockfrost->lastStatus());
        $this->assertSame([null, 1000, 2000, 3000, 3000, 3000], $this->delays);

        $this->assertSame([], $this->blockfrost()->getEpochsLatest());
        $this->assertCount(7, $this->requests);
    }

    /** @return array<string, array{int, string}> */
    public function for_other_failure(): array
    {
        return [
            'server error' => [500, '{}'],
            'bad gateway' => [502, '{}'],
            'not found' => [404, '{}'],
            'forbidden' => [403, '{}'],
            'invalid body' => [200, 'not json'],
        ];
    }

    /** @dataProvider for_other_failure */
    public function test_other_failures_stop_nothing(int $status, string $body): void
    {
        $this->answers = [new Response($status, [], $body)];
        $blockfrost = $this->blockfrost();

        $this->assertSame([], $blockfrost->getEpochsLatest());
        $this->assertNotSame(200, $blockfrost->lastStatus());
        $this->assertSame([], $this->blockfrost()->getEpochsLatest());
        $this->assertCount(2, $this->requests);
    }

    /** A stop on one Network and API Key stops the other Network and an API Key being checked. */
    public function test_the_stop_covers_every_client_built_here(): void
    {
        $this->answers = ['connect', 'connect'];
        $this->blockfrost('testnet')->getEpochsLatest();

        $mainnet = $this->blockfrost('mainnet');
        $checked = ChainSettings::keyClient('blockfrost', 'preview', 'previewOtherKey', 0)->request('GET', 'genesis');

        $this->assertSame([], $mainnet->getEpochsLatest());
        $this->assertSame(500, $mainnet->lastStatus());
        $this->assertSame(500, $checked['status_code']);
        $this->assertSame([], $checked['data']);
        $this->assertStringContainsString('earlier in this request', (string) json_encode($checked['error'] ?? ''));
        $this->assertStringNotContainsString('previewOtherKey', (string) json_encode($checked));
        $this->assertCount(2, $this->requests);
    }

    /** Guzzle's default handler, as on a live site: a refused connection to a local port. */
    public function test_the_default_handler_trips_the_stop(): void
    {
        ChainSettings::useHandler(null);
        $refused = ['proxy' => 'http://127.0.0.1:1', 'connect_timeout' => 2, 'timeout' => 2];
        $client = ChainSettings::keyClient('demeter', 'mainnet', 'blockfrostMainnetKey', 0);

        $first = $client->request('GET', 'genesis', $refused);
        $later = $client->request('GET', 'genesis', $refused);

        $this->assertSame(500, $first['status_code']);
        $this->assertStringContainsString('cURL error 7', (string) json_encode($first['error'] ?? ''));
        $this->assertSame(500, $later['status_code']);
        $this->assertStringContainsString('earlier in this request', (string) json_encode($later['error'] ?? ''));
    }

    public function test_a_handler_passed_to_the_client_trips_the_stop(): void
    {
        $failing = static function (RequestInterface $request): PromiseInterface {
            return Create::rejectionFor(new ConnectException('cURL error 7: Connection refused', $request));
        };
        $own = new Blockfrost('mainnet', new Logger('blockfrost', [new NullHandler()]));
        $own->setClient(ChainSettings::current()->client('mainnet', $failing));

        $own->getEpochsLatest();

        $this->assertSame(500, $own->lastStatus());
        $this->assertSame([], $this->blockfrost()->getEpochsLatest());
        $this->assertSame([], $this->requests);
    }

    public function test_an_unready_network_still_answers_locally_after_the_stop(): void
    {
        update_option(Admin::OPTION_KEY, [
            'chain_provider' => 'demeter',
            'demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey'],
        ]);
        $this->answers = ['connect', 'connect'];
        $this->blockfrost()->getEpochsLatest();

        $testnet = $this->blockfrost('testnet');

        $this->assertSame([], $testnet->getEpochsLatest());
        $this->assertSame(401, $testnet->lastStatus());
    }

    public function test_the_stop_is_not_stored(): void
    {
        global $wp_object_cache;

        $writes = [];
        add_filter('query', static function (string $query) use (&$writes) {
            if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query)) {
                $writes[] = $query;
            }

            return $query;
        });
        $first = $this->blockfrost();
        $later = $this->blockfrost('testnet');
        $cache = serialize($wp_object_cache->cache);
        $this->answers = ['connect', 'connect', new Response(200, [], '{"epoch": 500}')];

        $first->getEpochsLatest();
        $later->getEpochsLatest();

        $this->assertSame([], $writes);
        $this->assertSame($cache, serialize($wp_object_cache->cache));
        $this->assertCount(2, $this->requests);

        ChainSettings::useHandler($this->handler);

        $this->assertSame(['epoch' => 500], $this->blockfrost()->getEpochsLatest());
        $this->assertCount(3, $this->requests);
    }
}
