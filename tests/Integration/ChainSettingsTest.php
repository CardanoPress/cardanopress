<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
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
        Blockfrost::useProjectIds('', '');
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

    /** @return array<string, array{array<string, mixed>, string}> */
    public function for_provider(): array
    {
        return [
            'stored demeter beside a project id' => [
                $this->blockfrost(['mainnet' => 'mainnetAbc'], 'demeter'),
                'demeter',
            ],
            'stored blockfrost without a project id' => [$this->blockfrost([], 'blockfrost'), 'blockfrost'],
            'unset with a mainnet project id' => [$this->blockfrost(['mainnet' => 'mainnetAbc']), 'blockfrost'],
            'unset with a testnet project id' => [$this->blockfrost(['testnet' => 'preprodAbc']), 'blockfrost'],
            'unset without a project id' => [$this->blockfrost([]), 'demeter'],
            'unset with demeter keys' => [$this->demeter('preprod', ''), 'demeter'],
            'junk with a project id' => [$this->blockfrost(['mainnet' => 'mainnetAbc'], 'nexus'), 'blockfrost'],
            'junk without a project id' => [$this->blockfrost([], 'nexus'), 'demeter'],
            'nothing saved' => [[], 'demeter'],
        ];
    }

    /**
     * @dataProvider for_provider
     * @param array<string, mixed> $option
     */
    public function test_provider(array $option, string $expected): void
    {
        $this->assertSame($expected, ChainSettings::fromOption($option)->provider());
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
            'a blockfrost site keeps its project id prefix' => [
                $this->demeterKeys(['preview'], '', '') + $oldProjectId,
                'preprod',
                'cardano-preprod.blockfrost.io',
                'preprodOld',
            ],
            'blockfrost chosen keeps its project id prefix' => [
                $this->demeterKeys(['preview'], '', 'blockfrost') + $oldProjectId,
                'preprod',
                'cardano-preprod.blockfrost.io',
                'preprodOld',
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
        $header = 'cardano-preprod.blockfrost.io' === $host ? 'project_id' : 'dmtr-api-key';

        $this->assertSame($host, $request->getUri()->getHost());
        $this->assertSame($apiKey, $request->getHeaderLine($header));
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

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public function for_blockfrost_api_key(): array
    {
        return [
            'mainnet' => [$this->blockfrost(['mainnet' => 'mainnetAbc']), 'mainnet', 'mainnetAbc'],
            'preprod for testnet' => [$this->blockfrost(['testnet' => 'preprodAbc']), 'testnet', 'preprodAbc'],
            'preprod for mainnet' => [$this->blockfrost(['mainnet' => 'preprodAbc']), 'mainnet', ''],
            'mainnet for testnet' => [$this->blockfrost(['testnet' => 'mainnetAbc'], '', 'preprod'), 'testnet', ''],
            'preview for the preprod testnet' => [
                $this->blockfrost(['testnet' => 'previewAbc'], '', 'preprod'),
                'testnet',
                '',
            ],
            'retired testnet prefix' => [$this->blockfrost(['testnet' => 'testnetAbc'], '', 'preprod'), 'testnet', ''],
            'prefix naming no network' => [$this->blockfrost(['mainnet' => 'abcdefgh']), 'mainnet', 'abcdefgh'],
        ];
    }

    /**
     * A Blockfrost Project ID is used only for the Network its prefix names.
     *
     * @dataProvider for_blockfrost_api_key
     * @param array<string, mixed> $option
     */
    public function test_blockfrost_api_key(array $option, string $network, string $expected): void
    {
        $settings = ChainSettings::fromOption($option);

        $this->assertSame($expected, $settings->apiKey($network));
        $this->assertSame('' !== $expected, $settings->isReady($network));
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
            'another provider' => [$this->demeter('preprod', 'blockfrost'), false],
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

    /** @return array<string, array{string, string}> */
    public function for_project_ids_on_demeter(): array
    {
        return [
            'empty' => ['', ''],
            'set' => ['mainnetX', 'preprodX'],
        ];
    }

    /**
     * Extensions still set the stored Blockfrost Project IDs before they check readiness.
     *
     * @dataProvider for_project_ids_on_demeter
     */
    public function test_project_ids_change_nothing_on_a_demeter_site(string $mainnet, string $testnet): void
    {
        update_option(Admin::OPTION_KEY, $this->demeter('preprod', ''));

        Blockfrost::useProjectIds($mainnet, $testnet);
        $settings = ChainSettings::current();

        $this->assertSame('demeter', $settings->provider());
        $this->assertTrue(Blockfrost::isReady('mainnet'));
        $this->assertSame(self::DEMETER_KEYS['mainnet'], Blockfrost::getProjectId('mainnet'));
        $this->assertSame(self::DEMETER_KEYS['preprod'], $settings->apiKey('testnet'));
    }

    public function test_project_ids_override_the_saved_ones_on_a_blockfrost_site(): void
    {
        update_option(Admin::OPTION_KEY, $this->blockfrost(['mainnet' => 'mainnetOld', 'testnet' => 'preprodOld']));

        Blockfrost::useProjectIds('mainnetNew', '');

        $this->assertSame('mainnetNew', Blockfrost::getProjectId('mainnet'));
        $this->assertSame('preprodOld', Blockfrost::getProjectId('testnet'));
    }

    public function test_project_ids_make_a_site_with_nothing_saved_use_blockfrost(): void
    {
        delete_option(Admin::OPTION_KEY);

        Blockfrost::useProjectIds('mainnet_test', 'preprod_test');

        $this->assertSame('blockfrost', ChainSettings::current()->provider());
        $this->assertTrue(Blockfrost::isReady('mainnet'));
        $this->assertTrue(Blockfrost::isReady('testnet'));
    }
}
