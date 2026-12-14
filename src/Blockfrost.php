<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress;

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\Psr\Log\LoggerInterface;
use CardanoPress\Foundation\AbstractBlockfrost;

/**
 * @phpstan-type BlocksLatest array{
 *     time: int,
 *     height: int,
 *     hash: string,
 *     slot: int,
 *     epoch: int,
 *     epoch_slot: int,
 *     slot_leader: string,
 *     size: int,
 *     tx_count: int,
 *     output: string,
 *     fees: string,
 *     block_vrf: string,
 *     op_cert: string,
 *     op_cert_counter: string,
 *     previous_block: string,
 *     next_block: string,
 *     confirmations: int,
 * }
 *
 * @phpstan-type EpochParameters array{
 *     epoch: int,
 *     min_fee_a: int,
 *     min_fee_b: int,
 *     min_utxo?: string,
 *     pool_deposit: string,
 *     key_deposit: string,
 *     max_val_size: int|null,
 *     max_tx_size: int,
 *     coins_per_utxo_size: string|null,
 *     price_mem: int|null,
 *     price_step: int|null,
 *     collateral_percent: int|null,
 *     max_collateral_inputs: int|null,
 * }
 *
 * @phpstan-type ProtocolParameters array{
 *     minFeeA: int,
 *     minFeeB: int,
 *     minUtxo: string|null,
 *     poolDeposit: string,
 *     keyDeposit: string,
 *     maxValSize: int,
 *     maxTxSize: int,
 *     coinsPerUtxoSize: string,
 *     priceMem: int|null,
 *     priceStep: int|null,
 *     collateralPercentage: int|null,
 *     maxCollateralInputs: int|null,
 *     slot: int,
 * }
 *
 * @phpstan-type AddressDetails array{
 *     address: string,
 *     amount: array{unit: string, quantity: string}[],
 *     stake_address: string,
 *     type: string,
 *     script: bool,
 * }
 *
 * @phpstan-type AccountDetails array{
 *     stake_address: string,
 *     active: bool,
 *     active_epoch: int,
 *     controlled_amount: string,
 *     rewards_sum: string,
 *     withdrawals_sum: string,
 *     reserves_sum: string,
 *     treasury_sum: string,
 *     withdrawable_amount: string,
 *     pool_id: string,
 *     drep_id: string,
 * }
 *
 * @phpstan-type AccountHistory array{
 *     active_epoch: int,
 *     amount: string,
 *     pool_id: string,
 * }
 *
 * @phpstan-type EpochsLatest array{
 *     epoch: int,
 *     start_time: int,
 *     end_time: int,
 *     first_block_time: int,
 *     last_block_time: int,
 *     block_count: int,
 *     tx_count: int,
 *     output: string,
 *     fees: string,
 *     active_stake: string,
 * }
 *
 * @phpstan-type PoolInfo array{
 *     pool_id: string,
 *     hex: string,
 *     vrf_key: string,
 *     blocks_minted: int,
 *     blocks_epoch: int,
 *     live_stake: string,
 *     live_size: float,
 *     live_saturation: float,
 *     live_delegators: int,
 *     active_stake: string,
 *     active_size: float,
 *     declared_pledge: string,
 *     live_pledge: string,
 *     margin_cost: float,
 *     fixed_cost: string,
 *     reward_account: string,
 *     owners: string[],
 *     registration: string[],
 *     retirement: string[],
 * }
 *
 * @phpstan-type PoolDetails array{
 *     pool_id: string,
 *     hex: string,
 *     url: string,
 *     hash: string,
 *     ticker: string,
 *     name: string,
 *     description: string,
 *     homepage: string,
 * }
 *
 * @phpstan-type AssetMetadata array{
 *     name: string,
 *     description: string,
 *     ticker: string,
 *     url: string,
 *     logo: string,
 *     decimals: int,
 * }
 *
 * @phpstan-type Asset array{
 *     asset: string,
 *     policy_id: string,
 *     asset_name: string,
 *     fingerprint: string,
 *     quantity: string,
 *     onchain_metadata: array<string, mixed>|null,
 *     metadata: AssetMetadata|null,
 * }
 */
class Blockfrost extends AbstractBlockfrost
{
    protected static array $projectIds = array(
        'mainnet' => '',
        'testnet' => '',
    );

    /**
     * Queries the site's Chain Provider. A network that is not ready gets a client that answers every
     * request itself, so nothing is sent; the framework's constructor would pick the host from the API
     * Key's prefix, which a Demeter key does not have.
     *
     * @param string $queryNetwork The wallet's network: mainnet or testnet, or a saved preprod or preview.
     */
    public function __construct(string $queryNetwork, ?LoggerInterface $logger = null)
    {
        $this->client = ChainSettings::current()->client($queryNetwork);

        if (null !== $logger) {
            $this->setLogger($logger);
        }

        $this->initialize();
    }

    protected function initialize(): void
    {
        do_action('cardanopress_blockfrost_init', $this);

        if (isset($this->logger)) {
            return;
        }

        $this->setLogger(Application::getInstance()->logger('blockfrost'));
    }

    public function useLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Overrides the saved Blockfrost Project IDs for this request, on a site whose Chain Provider is
     * Blockfrost; on a Demeter site it changes nothing. Empty values keep the saved ones.
     *
     * @deprecated 2.0.0 The settings hold the API Keys; ChainSettings reads them.
     */
    public static function useProjectIds(string $mainnet, string $testnet): void
    {
        self::$projectIds['mainnet'] = $mainnet;
        self::$projectIds['testnet'] = $testnet;
    }

    /**
     * The Project IDs useProjectIds() set for this request.
     *
     * @internal
     * @return array<string, string>
     */
    public static function projectIdOverrides(): array
    {
        return self::$projectIds;
    }

    /**
     * The API Key the site's Chain Provider gets for a wallet network, or empty when it is not ready.
     * The name dates from Blockfrost, which calls its API Keys Project IDs.
     */
    public static function getProjectId(string $network): string
    {
        return ChainSettings::current()->apiKey($network);
    }

    public static function isReady(string $network): bool
    {
        return ChainSettings::current()->isReady($network);
    }

    public function setClient(BlockfrostClient $client): void
    {
        $this->client = $client;
    }

    public function getClient(): BlockfrostClient
    {
        return $this->client;
    }

    /** HTTP status of the last request, to tell a failed call from an empty result. */
    public function lastStatus(): int
    {
        return (int) ($this->lastResponse['status_code'] ?? 0);
    }

    /** @return BlocksLatest|array{} */
    public function blocksLatest(): array
    {
        $response = $this->request('blocks/latest');

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return EpochParameters|array{} */
    public function epochParameters(string $number): array
    {
        $response = $this->request('epochs/' . rawurlencode($number) . '/parameters');

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return ProtocolParameters|array{} */
    public function protocolParameters(): array
    {
        $block = $this->blocksLatest();

        if (! isset($block['epoch'], $block['slot'])) {
            return [];
        }

        $parameters = $this->epochParameters((string) $block['epoch']);

        // The wallet builds transactions from these, so none of them has a safe default.
        if (
            ! isset(
                $parameters['min_fee_a'],
                $parameters['min_fee_b'],
                $parameters['pool_deposit'],
                $parameters['key_deposit'],
                $parameters['max_val_size'],
                $parameters['max_tx_size'],
                $parameters['coins_per_utxo_size']
            )
        ) {
            if ([] !== $parameters) {
                $this->log('Incomplete protocol parameters: ' . print_r($parameters, true));
            }

            return [];
        }

        return [
            'minFeeA' => $parameters['min_fee_a'],
            'minFeeB' => $parameters['min_fee_b'],
            'minUtxo' => $parameters['min_utxo'] ?? null,
            'poolDeposit' => $parameters['pool_deposit'],
            'keyDeposit' => $parameters['key_deposit'],
            'maxValSize' => $parameters['max_val_size'],
            'maxTxSize' => $parameters['max_tx_size'],
            'coinsPerUtxoSize' => $parameters['coins_per_utxo_size'],
            'priceMem' => $parameters['price_mem'] ?? null,
            'priceStep' => $parameters['price_step'] ?? null,
            'collateralPercentage' => $parameters['collateral_percent'] ?? null,
            'maxCollateralInputs' => $parameters['max_collateral_inputs'] ?? null,
            'slot' => $block['slot'],
        ];
    }

    /** @return AddressDetails|array{} */
    public function getAddressDetails(string $key): array
    {
        $response = $this->request('addresses/' . rawurlencode($key));

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return AccountDetails|array{} */
    public function getAccountDetails(string $stake): array
    {
        $response = $this->request('accounts/' . rawurlencode($stake));

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return AccountHistory[]|array{} */
    public function getAccountHistory(string $address, int $page = 1, string $order = 'asc'): array
    {
        $response = $this->request('accounts/' . rawurlencode($address) . '/history', compact('page', 'order'));

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return EpochsLatest|array{} */
    public function getEpochsLatest(): array
    {
        $response = $this->request('epochs/latest');

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return PoolInfo|array{} */
    public function getPoolInfo(string $id): array
    {
        $response = $this->request('pools/' . rawurlencode($id));

        if (200 !== $response['status_code']) {
            return [];
        }

        // Demeter sends the count as a float.
        if (isset($response['data']['live_delegators'])) {
            $response['data']['live_delegators'] = (int) $response['data']['live_delegators'];
        }

        return $response['data'];
    }

    /** @return PoolDetails|array{} */
    public function getPoolDetails(string $id): array
    {
        $response = $this->request('pools/' . rawurlencode($id) . '/metadata');

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return array{unit: string, quantity: string}[]|array{} */
    public function associatedAssets(string $address, int $page = 1): array
    {
        $response = $this->request('accounts/' . rawurlencode($address) . '/addresses/assets', compact('page'));

        return 200 === $response['status_code'] ? $response['data'] : [];
    }

    /** @return Asset|array{} */
    public function specificAsset(string $key): array
    {
        $response = $this->request('assets/' . rawurlencode($key));

        return 200 === $response['status_code'] ? $response['data'] : [];
    }
}
