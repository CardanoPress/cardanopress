<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress\Actions;

use CardanoPress\Interfaces\HookInterface;
use CardanoPress\Helpers\HttpHelper;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Blockfrost;

class AdminAction implements HookInterface
{
    public const METADATA_RECURSION_LIMIT = 2;
    public const POOL_RETRY_KEY = 'cardanopress_pool_retry';

    /** @var array<string, array<string, mixed>>|null Pool data the page-load check is saving, only while it saves. */
    private ?array $checkedPoolData = null;

    public function setupHooks(): void
    {
        add_filter('pre_update_option_' . Admin::OPTION_KEY, [$this, 'savePoolDetails'], 10, 2);
        add_action('themeplate_page_' . Admin::OPTION_KEY . '_load', [$this, 'checkPoolDetails']);
    }


    /**
     * @param mixed $newValue
     * @param mixed $oldValue
     * @return mixed
     */
    public function savePoolDetails($newValue, $oldValue)
    {
        // The page-load check's own save: keep the pool data it just looked up.
        if (null !== $this->checkedPoolData) {
            $newValue['delegation_pool_data'] = $this->checkedPoolData;

            return $newValue;
        }

        if (
            ! empty($newValue['delegation_pool_data']) && ! empty($oldValue['delegation_pool_data']) && (
                $newValue['delegation_pool_id'] === $oldValue['delegation_pool_id'] ||
                empty(array_filter($newValue['blockfrost_project_id']))
            )
        ) {
            return $newValue;
        }

        $newValue['delegation_pool_data'] = $oldValue['delegation_pool_data'] ?? [];

        if (empty($newValue['delegation_pool_id'])) {
            return $newValue;
        }

        // A form post never carries the pool data: keep it while the pool IDs and API Keys are unchanged.
        if (
            ! empty($newValue['delegation_pool_data']) &&
            $newValue['delegation_pool_id'] === ($oldValue['delegation_pool_id'] ?? null) &&
            ($newValue['blockfrost_project_id'] ?? null) === ($oldValue['blockfrost_project_id'] ?? null)
        ) {
            return $newValue;
        }

        // The keys loaded at init are the ones this save replaces.
        if (is_array($newValue['blockfrost_project_id'] ?? null)) {
            Blockfrost::useProjectIds(
                (string) ($newValue['blockfrost_project_id']['mainnet'] ?? ''),
                (string) ($newValue['blockfrost_project_id']['testnet'] ?? '')
            );
        }

        $newValue['delegation_pool_data'] = $this->getPoolDetails($newValue['delegation_pool_id']);

        return $newValue;
    }

    public function checkPoolDetails(): void
    {
        $optionsValue = get_option(Admin::OPTION_KEY, []);
        $poolData = $optionsValue['delegation_pool_data'] ?? [];
        // Only pools that can be looked up and have no data; a failed lookup waits for the retry window.
        $missing = array_filter(
            $optionsValue['delegation_pool_id'] ?? [],
            static function ($poolId, $network) use ($poolData): bool {
                return '' !== $poolId && Blockfrost::isReady($network) && empty($poolData[$network]);
            },
            ARRAY_FILTER_USE_BOTH
        );

        if (empty($missing) || get_transient(self::POOL_RETRY_KEY) === $missing) {
            return;
        }

        $found = $this->getPoolDetails($missing);

        // Hold back only the pools still missing, so loads within the window do not try them again.
        set_transient(self::POOL_RETRY_KEY, array_diff_key($missing, array_filter($found)), HOUR_IN_SECONDS);

        $optionsValue['delegation_pool_data'] = array_merge($poolData, $found);

        $this->checkedPoolData = $optionsValue['delegation_pool_data'];

        update_option(Admin::OPTION_KEY, $optionsValue);

        $this->checkedPoolData = null;
    }

    /**
     * @param array<string, string> $poolIds
     * @return array<string, array<string, mixed>>
     */
    protected function getPoolDetails(array $poolIds): array
    {
        $poolDetails = [];

        foreach ($poolIds as $network => $poolId) {
            if ('' === $poolId || ! Blockfrost::isReady($network)) {
                continue;
            }

            $blockfrost = new Blockfrost($network);
            $poolDetails[$network] = $blockfrost->getPoolDetails($poolId);

            if (! empty($poolDetails[$network])) {
                $this->addPoolExtended($poolDetails[$network]);
            }
        }

        return $poolDetails;
    }

    /** @param array<string, mixed> $data */
    protected function addPoolExtended(array &$data): void
    {
        if (empty($data)) {
            return;
        }

        $extended = $this->checkPoolJson($data, 'url');

        if (! empty($extended)) {
            $data['extended'] = $extended;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function checkPoolJson(array $data, string $key, int $depth = 0): array
    {
        if (
            empty($data) ||
            ! isset($data[$key]) ||
            ! is_string($data[$key])
        ) {
            return [];
        }

        // Pool metadata URLs are attacker-influenced (on-chain). Bound the
        // recursive `extended` follow to avoid loops/abuse.
        if ($depth >= self::METADATA_RECURSION_LIMIT) {
            return $data;
        }

        $url = trim($data[$key]);

        // Guard against SSRF: only https here; wp_safe_remote_get() below
        // refuses internal, loopback and link-local hosts.
        if (! $this->isMetadataUrlAllowed($url)) {
            return [];
        }

        $args = HttpHelper::getRequestArgs($url);

        $response = wp_remote_retrieve_body(wp_safe_remote_get($url, $args));

        if ('' === $response) {
            return [];
        }

        $data = json_decode($response, true);

        if (empty($data)) {
            return [];
        }

        if (isset($data['extended'])) {
            return $this->checkPoolJson($data, 'extended', $depth + 1);
        }

        return $data;
    }

    protected function isMetadataUrlAllowed(string $url): bool
    {
        if ('' === $url || ! wp_http_validate_url($url)) {
            return false;
        }

        $parts = wp_parse_url($url);

        if (! is_array($parts)) {
            return false;
        }

        if ('https' !== strtolower((string) ($parts['scheme'] ?? ''))) {
            return false;
        }

        $host = $parts['host'] ?? '';

        if ('' === $host) {
            return false;
        }

        return true;
    }
}
