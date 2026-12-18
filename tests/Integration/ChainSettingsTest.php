<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;

class ChainSettingsTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const DEMETER_KEYS = [
        'mainnet' => 'blockfrostMainnetKey',
        'preprod' => 'blockfrostPreprodKey',
        'preview' => 'blockfrostPreviewKey',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    public function tear_down(): void
    {
        OfflineChain::register();

        parent::tear_down();
    }

    /**
     * @param array<string, string> $projectIds
     * @return array<string, mixed>
     */
    private function blockfrost(array $projectIds, string $provider = '', string $testnet = ''): array
    {
        return [
            'chain_provider' => $provider,
            'chain_testnet' => $testnet,
            'blockfrost_project_id' => $projectIds + ['mainnet' => '', 'testnet' => ''],
        ];
    }

    /** @return array<string, mixed> */
    private function demeter(string $testnet = 'preprod', string $provider = 'demeter'): array
    {
        return [
            'chain_provider' => $provider,
            'chain_testnet' => $testnet,
            'demeter_api_key' => self::DEMETER_KEYS,
        ];
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_provider(): array
    {
        return [
            'stored demeter beside a project id' => [$this->blockfrost(['mainnet' => 'mainnetAbc'], 'demeter')],
            'stored blockfrost with a project id' => [$this->blockfrost(['mainnet' => 'mainnetAbc'], 'blockfrost')],
            'stored blockfrost without a project id' => [$this->blockfrost([], 'blockfrost')],
            'unset with a mainnet project id' => [$this->blockfrost(['mainnet' => 'mainnetAbc'])],
            'unset with a testnet project id' => [$this->blockfrost(['testnet' => 'preprodAbc'])],
            'unset with demeter keys' => [$this->demeter('preprod', '')],
            'junk with a project id' => [$this->blockfrost(['mainnet' => 'mainnetAbc'], 'nexus')],
            'nothing saved' => [[]],
        ];
    }

    /**
     * @dataProvider for_provider
     * @param array<string, mixed> $option
     */
    public function test_provider_is_always_demeter(array $option): void
    {
        $this->assertSame('demeter', ChainSettings::fromOption($option)->provider());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public function for_testnet_network(): array
    {
        return [
            'stored wins over the project id prefix' => [
                $this->blockfrost(['testnet' => 'preprodAbc'], '', 'preview'),
                'preview',
            ],
            'derived from a preprod project id' => [$this->blockfrost(['testnet' => 'preprodAbc']), 'preprod'],
            'derived from a preview project id' => [$this->blockfrost(['testnet' => 'previewAbc']), 'preview'],
            'not derived from the retired testnet prefix' => [$this->blockfrost(['testnet' => 'testnetAbc']), ''],
            'unset without a project id' => [$this->demeter(''), ''],
            'junk' => [$this->demeter('mainnet'), ''],
        ];
    }

    /**
     * @dataProvider for_testnet_network
     * @param array<string, mixed> $option
     */
    public function test_testnet_network(array $option, string $expected): void
    {
        $settings = ChainSettings::fromOption($option);

        $this->assertSame($expected, $settings->network('testnet'));

        if ('' === $expected) {
            $this->assertFalse($settings->isReady('testnet'));
        }
    }

    /**
     * @param string[] $networks The Networks with a saved Demeter API Key.
     * @return array<string, mixed>
     */
    private function demeterKeys(array $networks, string $testnet = '', string $provider = 'demeter'): array
    {
        $keys = array_intersect_key(self::DEMETER_KEYS, array_flip($networks));

        return [
            'chain_provider' => $provider,
            'chain_testnet' => $testnet,
            'demeter_api_key' => $keys + ['mainnet' => '', 'preprod' => '', 'preview' => ''],
        ];
    }

    /** @return array<string, array{array<string, mixed>, string, string, string}> */
    public function for_testnet_read(): array
    {
        $preprodHost = 'cardano-preprod.blockfrost-m1.dmtr.host';
        $previewHost = 'cardano-preview.blockfrost-m1.dmtr.host';
        $preprodKey = self::DEMETER_KEYS['preprod'];
        $previewKey = self::DEMETER_KEYS['preview'];
        $bothKeys = $this->demeterKeys(['preprod', 'preview']);
        $oldProjectId = ['blockfrost_project_id' => ['mainnet' => '', 'testnet' => 'preprodOld']];
        $junkPreview = $this->demeterKeys(['preprod']);
        $junkPreview['demeter_api_key']['preview'] = ['blockfrostPreviewKey'];

        return [
            'only a preprod key, unset' => [$this->demeterKeys(['preprod']), 'preprod', $preprodHost, $preprodKey],
            'only a preview key, unset' => [$this->demeterKeys(['preview']), 'preview', $previewHost, $previewKey],
            'only a preview key, provider unset' => [
                $this->demeterKeys(['mainnet', 'preview'], '', ''),
                'preview',
                $previewHost,
                $previewKey,
            ],
            'both keys, unset, no project id' => [$bothKeys, '', '', ''],
            'both keys, unset, a preprod project id' => [
                $bothKeys + $oldProjectId,
                'preprod',
                $preprodHost,
                $preprodKey,
            ],
            'preprod chosen, only a preview key' => [$this->demeterKeys(['preview'], 'preprod'), 'preprod', '', ''],
            'only a preview key beside a preprod project id' => [
                $this->demeterKeys(['preview']) + $oldProjectId,
                'preview',
                $previewHost,
                $previewKey,
            ],
            'a preprod key beside a preview key of the wrong type' => [
                $junkPreview,
                'preprod',
                $preprodHost,
                $preprodKey,
            ],
            'a project id site reads its single demeter testnet key' => [
                $this->demeterKeys(['preview'], '', '') + $oldProjectId,
                'preview',
                $previewHost,
                $previewKey,
            ],
            'blockfrost chosen reads its single demeter testnet key' => [
                $this->demeterKeys(['preview'], '', 'blockfrost') + $oldProjectId,
                'preview',
                $previewHost,
                $previewKey,
            ],
            'blockfrost chosen, both keys, a preprod project id' => [
                $this->demeterKeys(['preprod', 'preview'], '', 'blockfrost') + $oldProjectId,
                'preprod',
                $preprodHost,
                $preprodKey,
            ],
            'blockfrost chosen, no demeter testnet key, a preprod project id' => [
                $this->demeterKeys(['mainnet'], '', 'blockfrost') + $oldProjectId,
                'preprod',
                '',
                '',
            ],
            'no demeter testnet key, a preview project id' => [
                $this->demeterKeys(['mainnet']) + ['blockfrost_project_id' => ['testnet' => 'previewOld']],
                'preview',
                '',
                '',
            ],
        ];
    }

    /**
     * Where a testnet wallet's read goes; an empty host means it is answered locally with a 401.
     *
     * @dataProvider for_testnet_read
     * @param array<string, mixed> $option
     */
    public function test_testnet_read(array $option, string $network, string $host, string $apiKey): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));
        $settings = ChainSettings::fromOption($option);

        $response = $settings->client('testnet', $stack, 0)->request('GET', 'blocks/latest');

        $this->assertSame($network, $settings->network('testnet'));
        $this->assertSame('' !== $host, $settings->isReady('testnet'));

        if ('' === $host) {
            $this->assertSame([], $history);
            $this->assertSame(401, $response['status_code']);

            return;
        }

        $request = $history[0]['request'];

        $this->assertSame($host, $request->getUri()->getHost());
        $this->assertSame($apiKey, $request->getHeaderLine('dmtr-api-key'));
    }

    /** @return array<string, array{string, string, string, string}> */
    public function for_stored_network_beside_an_inferred_one(): array
    {
        return [
            'preprod inferred, a stored preprod' => ['preprod', 'preprod', 'testnet', self::DEMETER_KEYS['preprod']],
            'preview inferred, a stored preprod' => ['preview', 'preprod', '', ''],
            'preview inferred, a stored preview' => ['preview', 'preview', 'testnet', self::DEMETER_KEYS['preview']],
            'preprod inferred, a stored preview' => ['preprod', 'preview', '', ''],
        ];
    }

    /**
     * Wallets connected before 1.36.5 can have preprod or preview saved as their network.
     *
     * @dataProvider for_stored_network_beside_an_inferred_one
     */
    public function test_a_stored_network_beside_an_inferred_one(
        string $keyNetwork,
        string $network,
        string $side,
        string $apiKey
    ): void {
        $settings = ChainSettings::fromOption($this->demeterKeys([$keyNetwork]));

        $this->assertSame($side, $settings->side($network));
        $this->assertSame($apiKey, $settings->apiKey($network));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_project_ids_only(): array
    {
        $projectIds = ['mainnet' => 'mainnetAbc', 'testnet' => 'preprodAbc'];

        return [
            'blockfrost chosen' => [$this->blockfrost($projectIds, 'blockfrost')],
            'provider unset' => [$this->blockfrost($projectIds)],
            'testnet network chosen' => [$this->blockfrost($projectIds, 'blockfrost', 'preprod')],
            'prefix naming no network' => [$this->blockfrost(['mainnet' => 'abcdefgh'], 'blockfrost')],
        ];
    }

    /**
     * A saved Blockfrost Project ID is never an API Key, and no request leaves the site.
     *
     * @dataProvider for_project_ids_only
     * @param array<string, mixed> $option
     */
    public function test_a_site_with_only_project_ids_reads_nothing(array $option): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));
        $settings = ChainSettings::fromOption($option);

        foreach (['mainnet', 'testnet'] as $network) {
            $response = $settings->client($network, $stack, 0)->request('GET', 'blocks/latest');

            $this->assertSame('', $settings->apiKey($network));
            $this->assertFalse($settings->isReady($network));
            $this->assertSame(401, $response['status_code']);
        }

        $this->assertFalse($settings->hasAnyReadySide());
        $this->assertSame([], $history);
    }

    /** @return array<string, array{string}> */
    public function for_other_provider(): array
    {
        return [
            'blockfrost' => ['blockfrost'],
            'unknown' => ['nexus'],
            'empty' => [''],
        ];
    }

    /**
     * @dataProvider for_other_provider
     */
    public function test_a_key_client_for_any_other_provider_answers_locally(string $provider): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));

        $response = ChainSettings::keyClient($provider, 'mainnet', 'mainnetAbc', 0, $stack)
            ->request('GET', 'genesis');

        $this->assertSame(['demeter'], ChainSettings::PROVIDERS);
        $this->assertSame(401, $response['status_code']);
        $this->assertSame([], $history);
    }

    public function test_demeter_api_key_per_network(): void
    {
        $preprod = ChainSettings::fromOption($this->demeter('preprod'));
        $preview = ChainSettings::fromOption($this->demeter('preview'));
        $unset = ChainSettings::fromOption($this->demeter(''));

        $this->assertSame(self::DEMETER_KEYS['mainnet'], $preprod->apiKey('mainnet'));
        $this->assertSame(self::DEMETER_KEYS['preprod'], $preprod->apiKey('testnet'));
        $this->assertSame(self::DEMETER_KEYS['preview'], $preview->apiKey('testnet'));
        $this->assertSame(self::DEMETER_KEYS['mainnet'], $unset->apiKey('mainnet'));
        $this->assertSame('', $unset->apiKey('testnet'));
        $this->assertTrue($preprod->hasAnyReadySide());
    }

    public function test_demeter_without_a_key_for_the_network_is_not_ready(): void
    {
        $option = $this->demeter('preview');
        $option['demeter_api_key']['preview'] = '';
        $settings = ChainSettings::fromOption($option);

        $this->assertTrue($settings->isReady('mainnet'));
        $this->assertFalse($settings->isReady('testnet'));
    }

    /** @return array<string, array{string}> */
    public function for_unknown_network(): array
    {
        return [
            'empty' => [''],
            'junk' => ['foo'],
            'capitalised' => ['Mainnet'],
        ];
    }

    /** @dataProvider for_unknown_network */
    public function test_unknown_network_is_not_ready(string $network): void
    {
        $settings = ChainSettings::fromOption($this->demeter());

        $this->assertSame('', $settings->side($network));
        $this->assertSame('', $settings->network($network));
        $this->assertFalse($settings->isReady($network));
    }

    /** @return array<string, array{string, string, string}> */
    public function for_side(): array
    {
        return [
            'mainnet' => ['mainnet', 'mainnet', self::DEMETER_KEYS['mainnet']],
            'testnet' => ['testnet', 'testnet', self::DEMETER_KEYS['preprod']],
            'a stored preprod matching the testnet network' => ['preprod', 'testnet', self::DEMETER_KEYS['preprod']],
            'a stored preview not matching it' => ['preview', '', ''],
        ];
    }

    /**
     * Wallets connected before 1.36.5 can have preprod or preview saved as their network.
     *
     * @dataProvider for_side
     */
    public function test_side(string $network, string $side, string $apiKey): void
    {
        $settings = ChainSettings::fromOption($this->demeter('preprod'));

        $this->assertSame($side, $settings->side($network));
        $this->assertSame($apiKey, $settings->apiKey($network));
    }

    /** @return array<string, array{mixed}> */
    public function for_not_an_array(): array
    {
        return [
            'null' => [null],
            'false' => [false],
            'string' => ['blockfrost'],
            'number' => [42],
        ];
    }

    /**
     * @dataProvider for_not_an_array
     * @param mixed $value
     */
    public function test_an_option_that_is_not_an_array_reads_as_empty($value): void
    {
        $settings = ChainSettings::fromOption($value);

        $this->assertSame('demeter', $settings->provider());
        $this->assertFalse($settings->hasAnyReadySide());
    }

    public function test_settings_with_values_of_the_wrong_type_are_not_ready(): void
    {
        $settings = ChainSettings::fromOption([
            'chain_provider' => ['demeter'],
            'chain_testnet' => 1,
            'blockfrost_project_id' => 'mainnetAbc',
            'demeter_api_key' => ['mainnet' => ['blockfrostMainnetKey']],
        ]);

        $this->assertSame('demeter', $settings->provider());
        $this->assertFalse($settings->hasAnyReadySide());
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public function for_same_chain(): array
    {
        $demeter = $this->demeter('preprod');
        $otherPreview = $demeter;
        $otherPreview['demeter_api_key']['preview'] = 'blockfrostOtherPreviewKey';
        $otherPreprod = $demeter;
        $otherPreprod['demeter_api_key']['preprod'] = 'blockfrostOtherPreprodKey';
        $otherPool = $demeter + ['delegation_pool_id' => ['mainnet' => 'pool1abc', 'testnet' => '']];

        return [
            'the same settings' => [$demeter, true],
            'other unrelated settings' => [$otherPool, true],
            'another key for the network not chosen' => [$otherPreview, true],
            'another key for the chosen network' => [$otherPreprod, false],
            'another testnet network' => [$this->demeter('preview'), false],
            'a saved blockfrost provider' => [$this->demeter('preprod', 'blockfrost'), true],
        ];
    }

    /**
     * @dataProvider for_same_chain
     * @param array<string, mixed> $other
     */
    public function test_same_chain(array $other, bool $expected): void
    {
        $settings = ChainSettings::fromOption($this->demeter('preprod'));

        $this->assertSame($expected, $settings->sameChainAs(ChainSettings::fromOption($other)));
    }

    public function test_an_unready_side_answers_locally(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        ChainSettings::useHandler($stack);

        $client = ChainSettings::fromOption($this->demeter(''))->client('testnet', $stack, 5);
        $response = $client->request('GET', 'blocks/latest');

        $this->assertSame([], $history);
        $this->assertSame(401, $response['status_code']);
        $this->assertSame([], $response['data']);
        $error = (string) json_encode($response['error'] ?? '');

        $this->assertStringContainsString('No API Key for this Network', $error);
    }

    public function test_current_reads_the_saved_option(): void
    {
        update_option(Admin::OPTION_KEY, $this->demeter('preview'));

        $settings = ChainSettings::current();

        $this->assertSame('demeter', $settings->provider());
        $this->assertSame(self::DEMETER_KEYS['preview'], $settings->apiKey('testnet'));
    }

    /** @return array<string, array{mixed}> */
    public function for_nothing_to_upgrade(): array
    {
        return [
            'null' => [null],
            'a string' => ['blockfrost'],
            'nothing saved' => [[]],
            'a demeter site' => [$this->demeter('preprod', '')],
            'demeter chosen' => [$this->demeter('', 'demeter')],
            'another provider' => [$this->demeter('', 'nexus')],
        ];
    }

    /**
     * @dataProvider for_nothing_to_upgrade
     * @param mixed $value
     */
    public function test_settings_without_blockfrost_need_no_upgrade($value): void
    {
        $this->assertNull(ChainSettings::withoutBlockfrost($value));
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public function for_upgrade_edge_case(): array
    {
        $kept = [
            'delegation_pool_id' => ['mainnet' => 'pool1abc', 'testnet' => ''],
            'recaptcha_key' => ['site' => 's'],
        ];

        return [
            'an empty project id group' => [['blockfrost_project_id' => []] + $kept, $kept],
            'a project id group of the wrong type' => [['blockfrost_project_id' => 'preprodAbc'] + $kept, $kept],
            'a testnet project id of the wrong type' => [
                ['blockfrost_project_id' => ['testnet' => ['preprodAbc']]] + $kept,
                $kept,
            ],
            'the retired testnet prefix' => [['blockfrost_project_id' => ['testnet' => 'testnetAbc']] + $kept, $kept],
            'a mainnet prefix on testnet' => [['blockfrost_project_id' => ['testnet' => 'mainnetAbc']] + $kept, $kept],
            'a testnet network of the wrong value' => [
                ['chain_testnet' => 'mainnet', 'blockfrost_project_id' => ['testnet' => 'preprodAbc']] + $kept,
                ['chain_testnet' => 'preprod'] + $kept,
            ],
            'blockfrost chosen beside other settings' => [['chain_provider' => 'blockfrost'] + $kept, $kept],
            'demeter chosen beside a project id' => [
                ['chain_provider' => 'demeter', 'blockfrost_project_id' => ['mainnet' => 'mainnetAbc']] + $kept,
                ['chain_provider' => 'demeter'] + $kept,
            ],
        ];
    }

    /**
     * @dataProvider for_upgrade_edge_case
     * @param array<string, mixed> $option
     * @param array<string, mixed> $expected
     */
    public function test_upgrade_edge_case(array $option, array $expected): void
    {
        $upgraded = ChainSettings::withoutBlockfrost($option);

        $this->assertSame($expected, $upgraded);
        $this->assertNull(ChainSettings::withoutBlockfrost($upgraded));
    }

    /** @return array<string, array{array<string, mixed>|null, array<string, string>}> */
    public function for_project_ids_handed_over(): array
    {
        return [
            'nothing saved' => [null, ['mainnet' => '', 'testnet' => '']],
            'only project ids saved' => [
                $this->blockfrost(['mainnet' => 'mainnetOld', 'testnet' => 'preprodOld'], 'blockfrost'),
                ['mainnet' => '', 'testnet' => ''],
            ],
            'a demeter site' => [
                $this->demeter('preprod', ''),
                self::DEMETER_KEYS + ['testnet' => self::DEMETER_KEYS['preprod']],
            ],
        ];
    }

    /**
     * Extensions such as ISPO 1.11.7 still hand core Blockfrost Project IDs before they check readiness.
     *
     * @dataProvider for_project_ids_handed_over
     * @param array<string, mixed>|null $option
     * @param array<string, string>     $apiKeys
     */
    public function test_project_ids_handed_over_change_nothing(?array $option, array $apiKeys): void
    {
        if (null === $option) {
            delete_option(Admin::OPTION_KEY);
        } else {
            update_option(Admin::OPTION_KEY, $option);
        }

        $before = $this->readThroughBlockfrost();

        Blockfrost::useProjectIds('mainnetX', 'preprodX');

        $after = $this->readThroughBlockfrost();

        $this->assertSame($before, $after);

        foreach (['mainnet', 'testnet'] as $network) {
            $this->assertSame($apiKeys[$network], $after[$network]['apiKey'], $network);
            $this->assertSame('' !== $apiKeys[$network], $after[$network]['ready'], $network);
            $this->assertSame('' === $apiKeys[$network] ? [] : ['dmtr-api-key'], $after[$network]['sent'], $network);
        }
    }

    /**
     * What Blockfrost reports and sends for each side, with every request recorded.
     *
     * @return array<string, array{apiKey: string, ready: bool, status: int, sent: string[]}>
     */
    private function readThroughBlockfrost(): array
    {
        $result = [];

        foreach (['mainnet', 'testnet'] as $network) {
            $sent = [];
            $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
            $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$sent) {
                $sent[] = $request->hasHeader('dmtr-api-key') ? 'dmtr-api-key' : $request->getUri()->getHost();

                return $request;
            }));
            ChainSettings::useHandler($stack);

            $blockfrost = new Blockfrost($network, new Logger('blockfrost'));
            $blockfrost->blocksLatest();

            $result[$network] = [
                'apiKey' => Blockfrost::getProjectId($network),
                'ready' => Blockfrost::isReady($network),
                'status' => $blockfrost->lastStatus(),
                'sent' => $sent,
            ];
        }

        return $result;
    }
}
