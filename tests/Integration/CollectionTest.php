<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Collection;
use PHPUnit\Framework\TestCase;
use Tests\LoadDependencies;

class CollectionTest extends TestCase
{
    use LoadDependencies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    protected function tearDown(): void
    {
        remove_all_filters('cardanopress_ipfs_gateway');
        parent::tearDown();
    }

    /** @param array<string, mixed> $metadata */
    private function parsedImage(array $metadata, string $key = 'onchain_metadata'): string
    {
        $collection = new Collection([
            'policy_id' => 'abc123',
            'asset_name' => '74657374',
            $key => $metadata,
        ]);

        return $collection->filteredAsset()['parsed_image'];
    }

    /** @return array<string, array{string, string}> */
    public function for_image_src(): array
    {
        $cid_v0 = 'QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM';
        $cid_v1 = 'bafkreidivzimqfqtoqxkrpge6bjyhlvxqs3rhe73owtmdulaxr5do5in7u';

        return [
            'https passthrough' => ['https://example.com/a.png', 'https://example.com/a.png'],
            'ipfs link' => ["ipfs://$cid_v0", "https://ipfs.filebase.io/ipfs/$cid_v0"],
            'ipfs link with ipfs path' => ["ipfs://ipfs/$cid_v0", "https://ipfs.filebase.io/ipfs/$cid_v0"],
            'ipfs link keeps its suffix' => [
                "ipfs://$cid_v0/1.png?x=ipfs:/y",
                "https://ipfs.filebase.io/ipfs/$cid_v0/1.png?x=ipfs:/y",
            ],
            'ipfs link with nothing left' => ['ipfs://', ''],
            'ipfs link with only the ipfs path' => ['ipfs://ipfs/', ''],
            'bare CIDv0' => [$cid_v0, "https://ipfs.filebase.io/ipfs/$cid_v0"],
            'bare CIDv1' => [$cid_v1, "https://ipfs.filebase.io/ipfs/$cid_v1"],
            'data uri passthrough' => ['data:image/png;base64,AAAA', 'data:image/png;base64,AAAA'],
            'unknown returns empty' => ['ftp://nope', ''],
            'empty returns empty' => ['', ''],
        ];
    }

    /** @dataProvider for_image_src */
    public function test_image_src(string $link, string $expected): void
    {
        $this->assertSame($expected, $this->parsedImage(['image' => $link]));
    }

    /** @return array<string, array{mixed, string}> */
    public function for_ipfs_gateway(): array
    {
        $default = 'https://ipfs.filebase.io/ipfs';

        return [
            'custom https base' => ['https://gateway.example.com/ipfs', 'https://gateway.example.com/ipfs'],
            'trailing slashes and spaces' => [' https://example.com/ipfs// ', 'https://example.com/ipfs'],
            'http with port' => ['http://127.0.0.1:8080/ipfs', 'http://127.0.0.1:8080/ipfs'],
            'nested path' => ['https://example.com/a/b/ipfs', 'https://example.com/a/b/ipfs'],
            'not a string' => [['https://gateway.example.com/ipfs'], $default],
            'empty' => ['', $default],
            'other scheme' => ['ftp://gateway.example.com/ipfs', $default],
            'relative' => ['/ipfs', $default],
            'no host' => ['https:///ipfs', $default],
            'no ipfs path' => ['https://gateway.example.com', $default],
            'path not ending in ipfs' => ['https://gateway.example.com/ipfs/x', $default],
            'look-alike path' => ['https://gateway.example.com/myipfs', $default],
            'query' => ['https://gateway.example.com/ipfs?key=1', $default],
            'empty query' => ['https://gateway.example.com/ipfs?', $default],
            'fragment' => ['https://gateway.example.com/ipfs#top', $default],
            'empty fragment' => ['https://gateway.example.com/ipfs#', $default],
            'credentials' => ['https://user:pass@gateway.example.com/ipfs', $default],
            'user only' => ['https://user@gateway.example.com/ipfs', $default],
            'subdomain template' => ['https://{cid}.ipfs.gateway.example.com', $default],
            'highest port' => ['https://example.com:65535/ipfs', 'https://example.com:65535/ipfs'],
            'port zero' => ['https://example.com:0/ipfs', $default],
            'port out of range' => ['https://example.com:99999/ipfs', $default],
            'empty port' => ['https://example.com:/ipfs', $default],
            'dots for a host' => ['https://../ipfs', $default],
            'empty host label' => ['https://gateway..example.com/ipfs', $default],
            'host label edged by a hyphen' => ['https://-gateway.example.com/ipfs', $default],
            'invalid IPv4 host' => ['https://999.999.999.999/ipfs', $default],
            'numeric last label' => ['https://gateway.example.123/ipfs', $default],
            'numeric first label' => ['https://123.example.com/ipfs', 'https://123.example.com/ipfs'],
            'at sign in path' => ['https://example.com/assets@v1/ipfs', 'https://example.com/assets@v1/ipfs'],
            'IPv6 host' => ['http://[::1]:8080/ipfs', 'http://[::1]:8080/ipfs'],
            'IPv6 host without brackets' => ['http://::1/ipfs', $default],
            'invalid IPv6 host' => ['http://[zz::1]/ipfs', $default],
            'percent-encoded path' => ['https://example.com/a%20b/ipfs', 'https://example.com/a%20b/ipfs'],
            'control character in path' => ["https://example.com/a\x01b/ipfs", $default],
            'space in path' => ['https://example.com/a b/ipfs', $default],
            'quote in path' => ['https://example.com/a"b/ipfs', $default],
            'angle brackets in path' => ['https://example.com/<a>/ipfs', $default],
            'backslash in path' => ['https://example.com/a\\b/ipfs', $default],
        ];
    }

    /**
     * @dataProvider for_ipfs_gateway
     * @param mixed $gateway
     */
    public function test_ipfs_gateway_filter($gateway, string $expected): void
    {
        add_filter('cardanopress_ipfs_gateway', fn () => $gateway);

        $this->assertSame($expected . '/QmHash', $this->parsedImage(['image' => 'ipfs://QmHash']));
        $this->assertSame(
            $expected . '/QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM',
            $this->parsedImage(['image' => 'QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM'])
        );
    }

    /** @return array<string, array{string, string}> */
    public function for_stored_image(): array
    {
        $legacy = 'https://ipfs.blockfrost.dev/ipfs';
        $filebase = 'https://ipfs.filebase.io/ipfs';
        $cid_v0 = 'QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM';
        $cid_v1 = 'bafkreidivzimqfqtoqxkrpge6bjyhlvxqs3rhe73owtmdulaxr5do5in7u';
        $custom = 'https://gateway.example.com/ipfs';

        return [
            'legacy link' => ["$legacy/$cid_v0", "$custom/$cid_v0"],
            'legacy link with ipfs path' => ["$legacy/ipfs/$cid_v0", "$custom/$cid_v0"],
            'legacy link keeps its suffix' => ["$legacy/$cid_v0/1.png?a=b#c", "$custom/$cid_v0/1.png?a=b#c"],
            'shipped default link' => ["$filebase/$cid_v1", "$custom/$cid_v1"],
            'shipped default link with ipfs path' => ["$filebase/ipfs/$cid_v1", "$custom/$cid_v1"],
            'legacy bare CIDv0' => ["$legacy$cid_v0", "$custom/$cid_v0"],
            'legacy bare CIDv1' => ["$legacy$cid_v1", "$custom/$cid_v1"],
            'legacy bare longer CIDv1' => ["{$legacy}{$cid_v1}abcd", "$custom/{$cid_v1}abcd"],
            'legacy bare CID with path' => ["$legacy$cid_v0/1.png", "$custom/$cid_v0/1.png"],
            'legacy bare CID with query' => ["$legacy$cid_v1?a=b", "$custom/$cid_v1?a=b"],
            'legacy bare CID with fragment' => ["$legacy$cid_v1#c", "$custom/$cid_v1#c"],
            'legacy look-alike CIDv1' => ["{$legacy}bafake", "{$legacy}bafake"],
            'legacy short CIDv0' => [$legacy . substr($cid_v0, 0, 45), $legacy . substr($cid_v0, 0, 45)],
            'legacy long CIDv0' => ["{$legacy}{$cid_v0}a", "{$legacy}{$cid_v0}a"],
            'legacy uppercase CIDv1' => [$legacy . strtoupper($cid_v1), $legacy . strtoupper($cid_v1)],
            'legacy base58 CIDv1' => [
                "{$legacy}zb2rhe5P4gXftAwvA4eXQ5HJwsER2owDyS9sKaQRRVQPn93bA",
                "{$legacy}zb2rhe5P4gXftAwvA4eXQ5HJwsER2owDyS9sKaQRRVQPn93bA",
            ],
            'shipped default bare CID' => ["$filebase$cid_v0", "$filebase$cid_v0"],
            'look-alike host' => [
                "https://ipfs.blockfrost.dev.example.com/ipfs/$cid_v0",
                "https://ipfs.blockfrost.dev.example.com/ipfs/$cid_v0",
            ],
            'look-alike path' => ["{$legacy}x/$cid_v0", "{$legacy}x/$cid_v0"],
            'other gateway' => ["https://other.example.com/ipfs/$cid_v0", "https://other.example.com/ipfs/$cid_v0"],
            'https image' => ['https://example.com/a.png', 'https://example.com/a.png'],
            'data uri' => ['data:image/png;base64,AAAA', 'data:image/png;base64,AAAA'],
            'empty' => ['', ''],
        ];
    }

    /** @dataProvider for_stored_image */
    public function test_rewrite_stored_image(string $stored, string $expected): void
    {
        add_filter('cardanopress_ipfs_gateway', fn () => 'https://gateway.example.com/ipfs');

        $this->assertSame($expected, Collection::rewriteStoredImage($stored));
    }

    public function test_rewrite_stored_image_to_the_shipped_default(): void
    {
        $cid = 'QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM';

        $this->assertSame(
            "https://ipfs.filebase.io/ipfs/$cid",
            Collection::rewriteStoredImage("https://ipfs.blockfrost.dev/ipfs$cid")
        );
    }

    public function test_image_src_joins_split_links(): void
    {
        $this->assertSame(
            'https://ipfs.filebase.io/ipfs/QmfUw3EJkD4zH9M6GAUDm8Aag1hLy89YxX2xMUvVp97CnM',
            $this->parsedImage(['image' => ['ipfs://QmfUw3EJkD4zH9M6G', 'AUDm8Aag1hLy89YxX2xMUvVp97CnM']])
        );
    }

    public function test_image_src_from_base64_logo(): void
    {
        $base64 = base64_encode('hello world');

        $this->assertSame('data:image/png;base64,' . $base64, $this->parsedImage(['logo' => $base64], 'metadata'));
        // A bare base64 string is only an image when it is a logo.
        $this->assertSame('', $this->parsedImage(['image' => $base64]));
    }

    public function test_grab_handle_returns_name_for_handle_policy(): void
    {
        $collection = new Collection([
            'policy_id' => Collection::ADA_HANDLE['mainnet'],
            'onchain_metadata' => ['name' => '$myhandle'],
        ]);

        $this->assertSame('$myhandle', $collection->grabHandle());
    }

    public function test_grab_handle_returns_empty_for_non_handle_policy(): void
    {
        $collection = new Collection([
            'policy_id' => 'someotherpolicyid',
            'onchain_metadata' => ['name' => '$myhandle'],
        ]);

        $this->assertSame('', $collection->grabHandle());
    }

    public function test_grab_handle_returns_empty_for_empty_data(): void
    {
        $this->assertSame('', (new Collection([]))->grabHandle());
    }

    /** @return array<string, array{mixed}> */
    public function for_no_onchain_metadata(): array
    {
        return [
            'empty object' => [[]],
            'null' => [null],
        ];
    }

    /**
     * Blockfrost answers an asset without on-chain metadata with null, Demeter with {}.
     *
     * @dataProvider for_no_onchain_metadata
     * @param mixed $onchainMetadata
     */
    public function test_an_asset_without_onchain_metadata($onchainMetadata): void
    {
        $collection = new Collection([
            'policy_id' => Collection::ADA_HANDLE['mainnet'],
            'asset_name' => '74657374', // "test"
            'onchain_metadata' => $onchainMetadata,
            'metadata' => null,
        ]);
        $asset = $collection->filteredAsset(1);

        $this->assertSame('', $collection->grabHandle());
        $this->assertSame('test', $asset['packed_name']);
        $this->assertSame('', $asset['parsed_image']);
    }

    public function test_filtered_asset_skips_empty_data(): void
    {
        $this->assertSame([], (new Collection([]))->filteredAsset());
    }

    public function test_filtered_asset_skips_metadata_only_policy_key(): void
    {
        // onchain_metadata with a single key equal to the policy_id is treated as skippable.
        $collection = new Collection([
            'policy_id' => 'abc123',
            'asset_name' => '74657374', // "test"
            'onchain_metadata' => ['abc123' => 'whatever'],
        ]);

        $this->assertSame([], $collection->filteredAsset());
    }

    public function test_filtered_asset_builds_expected_shape(): void
    {
        $collection = new Collection([
            'policy_id' => 'abc123',
            'asset_name' => '74657374', // hex for "test"
            'onchain_metadata' => [
                'name' => 'Test Asset',
                'image' => 'ipfs://QmHash',
            ],
        ]);

        $result = $collection->filteredAsset(5);

        $this->assertSame(5, $result['_quantity']);
        $this->assertSame('test', $result['packed_name']);
        $this->assertSame('https://ipfs.filebase.io/ipfs/QmHash', $result['parsed_image']);
    }

    /** @return array<string, array{?string, string}> */
    public function for_packed_name(): array
    {
        return [
            'CIP-68 user token (222)' => ['000de1402d2d302d2d', '--0--'],
            'CIP-68 reference token (100)' => ['000643b02d2d302d2d', '--0--'],
            'CIP-68 fungible token (333)' => ['0014df104841434b534e454b', 'HACKSNEK'],
            'CIP-68 rich fungible token (444)' => ['001bc2804368696c6c204f7574', 'Chill Out'],
            'other CIP-67 label (500)' => ['001f4d70526f79616c7479', 'Royalty'],
            'label only' => ['000de140', ''],
            'label with a non-zero last nibble' => ['000de1412d2d302d2d', '?A--0--'],
            'label with a wrong checksum' => ['000de1502d2d302d2d', '?P--0--'],
            'label with a non-zero first nibble' => ['100de1402d2d302d2d', "\x10\r?@--0--"],
            'plain name' => ['74657374', 'test'],
            'plain handle name' => ['6b65726d616765', 'kermage'],
            'empty name' => ['', ''],
            'null name' => [null, ''],
        ];
    }

    /** @dataProvider for_packed_name */
    public function test_packed_name(?string $assetName, string $expected): void
    {
        $collection = new Collection([
            'policy_id' => 'abc123',
            'asset_name' => $assetName,
        ]);

        $this->assertSame($expected, $collection->filteredAsset()['packed_name']);
    }
}
