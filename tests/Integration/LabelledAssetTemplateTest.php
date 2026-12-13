<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Collection;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class LabelledAssetTemplateTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function userTokenAsset(array $metadata): array
    {
        $collection = new Collection([
            'policy_id' => Collection::ADA_HANDLE['mainnet'],
            'asset_name' => '000de1402d2d302d2d',
            'onchain_metadata' => $metadata + ['image' => 'ipfs://QmHash'],
        ]);

        return $collection->filteredAsset(1);
    }

    /** @param array<string, mixed> $asset */
    private function render(string $part, array $asset): string
    {
        ob_start();
        include getcwd() . "/templates/part/$part.php";

        return (string) ob_get_clean();
    }

    public function test_image_alt_omits_the_asset_label(): void
    {
        $html = $this->render('asset-image', $this->userTokenAsset(['name' => '$--0--']));

        $this->assertMatchesRegularExpression('/<img\b[^>]*\salt="--0--"/', $html);
    }

    public function test_name_prefers_the_metadata_name(): void
    {
        $html = $this->render('asset-name', $this->userTokenAsset(['name' => '$--0--']));

        $this->assertSame('<span class="text-2xl">$--0--</span>', trim($html));
    }

    public function test_name_without_metadata_name_omits_the_asset_label(): void
    {
        $html = $this->render('asset-name', $this->userTokenAsset([]));

        $this->assertSame('<span class="text-2xl">--0--</span>', trim($html));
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
    public function test_name_without_onchain_metadata_is_the_asset_name($onchainMetadata): void
    {
        $asset = (new Collection([
            'policy_id' => 'abc123',
            'asset_name' => '000de1402d2d302d2d',
            'onchain_metadata' => $onchainMetadata,
        ]))->filteredAsset(1);

        $this->assertSame('<span class="text-2xl">--0--</span>', trim($this->render('asset-name', $asset)));
    }
}
