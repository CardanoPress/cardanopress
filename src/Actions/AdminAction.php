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
use PBWebDev\CardanoPress\ChainSettings;

class AdminAction implements HookInterface
{
    public const METADATA_RECURSION_LIMIT = 2;
    public const POOL_RETRY_KEY = 'cardanopress_pool_retry';
    /** Followed by the user ID: the API Key warnings that user's last save raised. */
    public const KEY_WARNINGS_PREFIX = 'cardanopress_key_warnings_';
    private const NETWORK_MAGIC = ['mainnet' => 764824073, 'preprod' => 1, 'preview' => 2];

    /** @var array<string, array<string, mixed>>|null Pool data the page-load check is saving, only while it saves. */
    private ?array $checkedPoolData = null;

    /** Whether the write in progress skips the settings-save checks. */
    private static bool $skipChecks = false;

    /**
     * Stores the settings without the pool lookup and the API Key check that a settings save runs, so the
     * write sends no chain request.
     *
     * @param array<string, mixed> $value
     */
    public static function saveWithoutChecks(array $value): void
    {
        $skipping = self::$skipChecks;
        self::$skipChecks = true;

        try {
            update_option(Admin::OPTION_KEY, $value);
        } finally {
            self::$skipChecks = $skipping;
        }
    }

    public function setupHooks(): void
    {
        add_filter('pre_update_option_' . Admin::OPTION_KEY, [$this, 'savePoolDetails'], 10, 2);
        add_action('themeplate_page_' . Admin::OPTION_KEY . '_load', [$this, 'checkPoolDetails']);
        add_action('update_option_' . Admin::OPTION_KEY, [$this, 'checkApiKeys'], 10, 2);
        // A site's first save adds the option, and that runs no update hook.
        add_action('add_option_' . Admin::OPTION_KEY, [$this, 'checkFirstApiKeys'], 10, 2);
    }

    /** @param mixed $value */
    public function checkFirstApiKeys(string $option, $value): void
    {
        $this->checkApiKeys([], $value);
    }

    /**
     * Asks each API Key that changed for the genesis of the Network it was saved for. It only warns: the save stands.
     *
     * @param mixed $oldValue
     * @param mixed $newValue
     */
    public function checkApiKeys($oldValue, $newValue): void
    {
        if (self::$skipChecks) {
            return;
        }

        $userId = get_current_user_id();
        $changed = $this->changedApiKeys($oldValue, $newValue);

        if (0 === $userId || [] === $changed) {
            return;
        }

        $warnings = [];

        foreach ($changed as $network => $apiKey) {
            $warning = $this->checkApiKey($network, $apiKey);

            if ('' !== $warning) {
                $warnings[] = $warning;
            }
        }

        // A transient, since the settings page redirects after the save.
        if ([] === $warnings) {
            delete_transient(self::KEY_WARNINGS_PREFIX . $userId);
        } else {
            set_transient(self::KEY_WARNINGS_PREFIX . $userId, $warnings, HOUR_IN_SECONDS);
        }
    }

    /**
     * @param mixed $oldValue
     * @param mixed $newValue
     * @return array<string, string> The changed Demeter API Keys, by Network.
     */
    private function changedApiKeys($oldValue, $newValue): array
    {
        $key = 'demeter_api_key';
        $old = is_array($oldValue) && is_array($oldValue[$key] ?? null) ? $oldValue[$key] : [];
        $new = is_array($newValue) && is_array($newValue[$key] ?? null) ? $newValue[$key] : [];
        $changed = [];

        foreach (array_keys(self::NETWORK_MAGIC) as $network) {
            $apiKey = $new[$network] ?? '';

            if (is_string($apiKey) && '' !== $apiKey && $apiKey !== ($old[$network] ?? '')) {
                $changed[$network] = $apiKey;
            }
        }

        return $changed;
    }

    private function checkApiKey(string $network, string $apiKey): string
    {
        $response = ChainSettings::keyClient('demeter', $network, $apiKey, 0)
            ->request('GET', 'genesis', ['timeout' => 3, 'connect_timeout' => 3]);
        $subject = __('Demeter API Key', 'cardanopress');
        $magic = $response['data']['network_magic'] ?? null;

        if (200 === $response['status_code'] && is_int($magic)) {
            if (self::NETWORK_MAGIC[$network] === $magic) {
                return '';
            }

            $actual = array_search($magic, self::NETWORK_MAGIC, true);

            return sprintf(
                /* translators: 1: API Key name, 2: the Network it was saved for, 3: the Network it belongs to */
                __('The %1$s for %2$s belongs to %3$s.', 'cardanopress'),
                $subject,
                ucfirst($network),
                false === $actual ? __('another Network', 'cardanopress') : ucfirst($actual)
            );
        }

        if (in_array($response['status_code'], [401, 403], true)) {
            /* translators: 1: API Key name, 2: the Network it was saved for */
            return sprintf(__('The %1$s for %2$s was rejected.', 'cardanopress'), $subject, ucfirst($network));
        }

        /* translators: 1: API Key name, 2: the Network it was saved for */
        return sprintf(__('The %1$s for %2$s could not be checked.', 'cardanopress'), $subject, ucfirst($network));
    }

    /**
     * @param mixed $newValue
     * @param mixed $oldValue
     * @return mixed
     */
    public function savePoolDetails($newValue, $oldValue)
    {
        if (self::$skipChecks) {
            return $newValue;
        }

        // The page-load check's own save: keep the pool data it just looked up.
        if (null !== $this->checkedPoolData) {
            $newValue['delegation_pool_data'] = $this->checkedPoolData;

            return $newValue;
        }

        // The saved settings are the ones this save replaces, so the lookup uses the settings being saved.
        $next = ChainSettings::fromOption($newValue);

        if (
            ! empty($newValue['delegation_pool_data']) && ! empty($oldValue['delegation_pool_data']) && (
                $newValue['delegation_pool_id'] === $oldValue['delegation_pool_id'] ||
                ! $next->hasAnyReadySide()
            )
        ) {
            return $newValue;
        }

        $newValue['delegation_pool_data'] = $oldValue['delegation_pool_data'] ?? [];

        if (empty($newValue['delegation_pool_id'])) {
            return $newValue;
        }

        // A form post never carries the pool data: keep it while the pool IDs and chain settings are unchanged.
        if (
            ! empty($newValue['delegation_pool_data']) &&
            $newValue['delegation_pool_id'] === ($oldValue['delegation_pool_id'] ?? null) &&
            $next->sameChainAs(ChainSettings::fromOption($oldValue))
        ) {
            return $newValue;
        }

        $newValue['delegation_pool_data'] = $this->getPoolDetails($newValue['delegation_pool_id'], $next);

        return $newValue;
    }

    public function checkPoolDetails(): void
    {
        $optionsValue = get_option(Admin::OPTION_KEY, []);
        $poolData = $optionsValue['delegation_pool_data'] ?? [];
        $settings = ChainSettings::current();
        // Only pools that can be looked up and have no data; a failed lookup waits for the retry window.
        $missing = array_filter(
            $optionsValue['delegation_pool_id'] ?? [],
            static function ($poolId, $network) use ($poolData, $settings): bool {
                return '' !== $poolId && $settings->isReady($network) && empty($poolData[$network]);
            },
            ARRAY_FILTER_USE_BOTH
        );

        if (empty($missing) || get_transient(self::POOL_RETRY_KEY) === $missing) {
            return;
        }

        $found = $this->getPoolDetails($missing, $settings);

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
    protected function getPoolDetails(array $poolIds, ChainSettings $settings): array
    {
        $poolDetails = [];

        foreach ($poolIds as $network => $poolId) {
            if ('' === $poolId || ! $settings->isReady($network)) {
                continue;
            }

            $blockfrost = new Blockfrost($network);
            $blockfrost->setClient($settings->client($network));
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
