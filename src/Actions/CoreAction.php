<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress\Actions;

use CardanoPress\Helpers\NumberHelper;
use CardanoPress\Interfaces\HookInterface;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Collection;
use PBWebDev\CardanoPress\Manifest;
use PBWebDev\CardanoPress\Profile;
use Throwable;
use WP_User;

class CoreAction implements HookInterface
{
    public const RECHECK_HOOK = 'cardanopress_recheck_roles';
    public const CHECKED_META = 'cardanopress_last_checked';
    public const STAKE_META = 'cardanopress_connected_stake';
    public const ASSET_CACHE_PREFIX = 'cardanopress_asset_';
    /** User option listing the roles the wallet check gave on the current site. */
    public const GIVEN_ROLES = 'cardanopress_given_roles';

    protected Application $application;

    public function __construct()
    {
        $this->application = Application::getInstance();
    }

    public function setupHooks(): void
    {
        add_action('wp_login', [$this, 'doWalletStatusChecks'], 10, 2);
        add_action('parse_request', [$this, 'maybeRedirect']);
        add_action('init', [$this, 'scheduleRecheck']);
        add_action(self::RECHECK_HOOK, [$this, 'recheckConnectedUsers']);
        add_action('deactivate_' . plugin_basename($this->application->getPluginFile()), [$this, 'unscheduleRecheck']);
        add_filter('cardanopress_testnet_network', [$this, 'testnetNetwork']);
        add_action('add_user_role', [$this, 'forgetGivenRole'], 10, 2);
        add_action('remove_user_role', [$this, 'forgetGivenRole'], 10, 2);
        add_action('set_user_role', [$this, 'forgetGivenRole'], 10, 2);
    }

    /**
     * Tells the framework which Network the wallets' testnet side reads, so its Cardanoscan links open the
     * matching explorer. With none resolved, the framework keeps its own default.
     *
     * @param mixed $network
     * @return mixed
     */
    public function testnetNetwork($network)
    {
        $resolved = ChainSettings::current()->network('testnet');

        return '' === $resolved ? $network : $resolved;
    }

    public static function challengeMessage(string $token): string
    {
        $message = (string) apply_filters(
            'cardanopress_data_message',
            sprintf(
                /* translators: 1: site name, 2: site host, 3: login nonce */
                __('Login to %1$s (%2$s) -- One-time nonce: %3$s', 'cardanopress'),
                get_bloginfo('name'),
                (string) wp_parse_url(home_url(), PHP_URL_HOST),
                $token
            ),
            $token
        );

        // A callback that drops the one-time nonce would make signatures replayable.
        if (false === strpos($message, $token)) {
            $message .= ' -- One-time nonce: ' . $token;
        }

        return $message;
    }

    public function doWalletStatusChecks(string $username, WP_User $user): void
    {
        $userProfile = new Profile($user);

        $this->checkManagedRoles($userProfile);
        $this->refreshWallet($user, $userProfile);
    }

    protected function refreshWallet(WP_User $user, Profile $userProfile): void
    {
        if (! $this->application->isReady()) {
            return;
        }

        $queryNetwork = $userProfile->connectedNetwork();
        $stakeAddress = $userProfile->connectedStake();

        if (! $queryNetwork || ! $stakeAddress) {
            return;
        }

        update_user_meta($user->ID, self::CHECKED_META, time());

        if (! Blockfrost::isReady($queryNetwork)) {
            return;
        }

        $blockfrost = new Blockfrost($queryNetwork);

        // First, so that a callback can still give the user a role taken back here, in the same check.
        $taken = $this->takeBackUnnamedRoles($userProfile);

        do_action('cardanopress_wallet_status_checks', $user, $blockfrost);

        // A callback may have done so through a user object of its own, which the next role saved here would undo.
        if ($taken) {
            $user->for_site($user->get_site_id());
        }

        $assetsUnmet = $this->syncAssetRoles($stakeAddress, $userProfile, $blockfrost);
        $this->syncDelegationRole($stakeAddress, $queryNetwork, $userProfile, $blockfrost, $assetsUnmet);
    }

    public function scheduleRecheck(): void
    {
        $event = wp_get_scheduled_event(self::RECHECK_HOOK);

        // Sites upgrading from the old daily schedule are moved to hourly
        if (is_object($event) && 'hourly' !== ($event->schedule ?? '')) {
            wp_clear_scheduled_hook(self::RECHECK_HOOK);

            $event = false;
        }

        if (! $event) {
            wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::RECHECK_HOOK);
        }
    }

    public function unscheduleRecheck(): void
    {
        wp_clear_scheduled_hook(self::RECHECK_HOOK);
    }

    /** Hourly: recheck a batch of connected users, the never or longest ago checked first. */
    public function recheckConnectedUsers(): void
    {
        if (! $this->application->isReady()) {
            return;
        }

        $limit = max(1, (int) apply_filters('cardanopress_recheck_batch', 20));
        $connected = ['key' => self::STAKE_META, 'value' => '', 'compare' => '!='];

        $users = get_users([
            'number' => $limit,
            'meta_query' => [
                'relation' => 'AND',
                $connected,
                ['key' => self::CHECKED_META, 'compare' => 'NOT EXISTS'],
            ],
        ]);

        if (count($users) < $limit) {
            $users = array_merge($users, get_users([
                'number' => $limit - count($users),
                'meta_key' => self::CHECKED_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'orderby' => 'meta_value_num',
                'order' => 'ASC',
                'meta_query' => [$connected], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            ]));
        }

        foreach ($users as $user) {
            try {
                $this->refreshWallet($user, new Profile($user));
            } catch (Throwable $error) {
                $this->application->logger('actions')->error($error->getMessage());
            }
        }
    }

    public function checkManagedRoles(Profile $userProfile): void
    {
        $roles = $this->application->option('managed_roles');

        if (
            empty($roles) ||
            ! $userProfile->connectedNetwork() ||
            ! $userProfile->connectedWallet() ||
            ! $userProfile->connectedStake()
        ) {
            return;
        }

        foreach ($roles as $role) {
            if (!$userProfile->hasRole($role)) {
                continue;
            }

            $userProfile->removeRole($role);
        }
    }

    /**
     * The roles that the role settings never take back.
     *
     * @return string[]
     */
    protected function protectedRoles(): array
    {
        return ['administrator', (string) get_option('default_role')];
    }

    /** @return string[] */
    protected function givenRoles(int $userId): array
    {
        $given = get_user_option(self::GIVEN_ROLES, $userId);

        return array_filter(is_array($given) ? $given : [], function ($role) {
            return is_string($role) && '' !== $role;
        });
    }

    /** @param string[] $roles */
    protected function saveGivenRoles(int $userId, array $roles): void
    {
        if (empty($roles)) {
            delete_user_option($userId, self::GIVEN_ROLES);

            return;
        }

        update_user_option($userId, self::GIVEN_ROLES, array_values(array_unique($roles)));
    }

    /** Record the role as well, unless the user already had it from elsewhere. */
    protected function giveRole(Profile $userProfile, string $role): void
    {
        $userId = $userProfile->getData('ID');
        // Only the saved caps show a role that is not registered now, or that a callback gave through its own object.
        $had = isset((new WP_User($userId))->caps[$role]);
        $isOurs = ! $had || in_array($role, $this->givenRoles($userId), true);

        $userProfile->addRole($role);

        // Adding the role ran forgetGivenRole() and other callbacks, so the record is read again.
        if ($isOurs) {
            $this->saveGivenRoles($userId, array_merge($this->givenRoles($userId), [$role]));
        }
    }

    /**
     * Whoever else changes a recorded role takes it over.
     *
     * @param mixed $role Other plugins can fire the role actions without a role name.
     */
    public function forgetGivenRole(int $userId, $role): void
    {
        $given = $this->givenRoles($userId);

        if (in_array($role, $given, true)) {
            $this->saveGivenRoles($userId, array_diff($given, [$role]));
        }
    }

    /**
     * Take back the recorded roles no setting names any more; a role a setting names follows that setting.
     * WordPress cannot remove a role that is not registered now, so that one stays recorded.
     */
    protected function takeBackUnnamedRoles(Profile $userProfile): bool
    {
        if (! apply_filters('cardanopress_manage_gated_roles', true)) {
            return false;
        }

        $named = array_column($this->getAssetAccess(), 'role');
        $named[] = (string) $this->application->option('ua_additional_role');
        $given = $this->givenRoles($userProfile->getData('ID'));
        $taken = false;

        foreach (array_diff($given, $named, $this->protectedRoles()) as $role) {
            if ($userProfile->hasRole($role)) {
                $userProfile->removeRole($role);

                $taken = true;
            }
        }

        return $taken;
    }

    /** @return array<int, array<string, string>> */
    protected function getAssetAccess(): array
    {
        $assetAccess = (array) $this->application->option('asset_access');

        return array_values(array_filter($assetAccess, function ($access) {
            return ! empty($access['id']) && ! empty($access['role']);
        }));
    }

    /** Roles are only handled on mainnet, unless a site opts in for test networks. */
    protected function canHandleRoles(string $network): bool
    {
        return 'mainnet' === $network || (bool) apply_filters('cardanopress_allow_testnet_roles', false);
    }

    /**
     * On a network where roles aren't handled nothing is granted and the gated roles
     * are removed, or a holder could keep a role by reconnecting a test wallet.
     *
     * @param string[] $backed
     * @param string[] $removable
     */
    protected function syncRolesFor(
        string $network,
        Profile $userProfile,
        array $backed,
        array $removable,
        bool $complete
    ): void {
        if ($this->canHandleRoles($network)) {
            $this->syncRoles($userProfile, $backed, $removable, $complete, true);

            return;
        }

        $this->syncRoles($userProfile, [], $removable, true, false);
    }

    /**
     * The role names that other plugins list in the filter `cardanopress_kept_roles`, which gets the list,
     * empty at first, and the user being checked. Asset Access and Delegation User Access leave those roles with
     * a user who doesn't meet them, but never give one because of it.
     *
     * The wallet check applies it after it has read the user's assets, and only when it is about to take a role
     * back: at most once for the Asset Access roles, and once for the Additional Role. It doesn't apply it on a
     * test network where roles aren't handled, to a role that no setting names any more, or to Managed Roles.
     *
     * @return mixed[] Whatever the callbacks listed, so compare strictly.
     */
    protected function keptRoles(Profile $userProfile): array
    {
        $kept = apply_filters('cardanopress_kept_roles', [], $userProfile->getData());

        return is_array($kept) ? $kept : [];
    }

    /**
     * Add the backed roles. Remove the removable ones the holdings no longer back,
     * but only after a complete and successful fetch, and not those another plugin keeps.
     *
     * @param string[] $backed
     * @param string[] $removable
     * @param bool $keepable Whether other plugins can keep a removable role.
     */
    protected function syncRoles(
        Profile $userProfile,
        array $backed,
        array $removable,
        bool $complete,
        bool $keepable
    ): void {
        foreach ($backed as $role) {
            if (! $userProfile->hasRole($role)) {
                $this->giveRole($userProfile, $role);
            }
        }

        if (! $complete || ! apply_filters('cardanopress_manage_gated_roles', true)) {
            return;
        }

        $protected = $this->protectedRoles();
        $kept = $keepable ? null : [];

        foreach (array_unique($removable) as $role) {
            if (
                '' === $role ||
                in_array($role, $backed, true) ||
                in_array($role, $protected, true) ||
                ! $userProfile->hasRole($role)
            ) {
                continue;
            }

            $kept ??= $this->keptRoles($userProfile);

            if (! in_array($role, $kept, true)) {
                $userProfile->removeRole($role);
            }
        }
    }

    /**
     * Asset details, cached per Network and unit, so a site that moves its testnet side to another
     * Network never reads the old one's answers. Null when the request failed.
     *
     * @param string $network The wallet's network, as the user profile saved it.
     * @return array<string, mixed>|null
     */
    protected function assetDetails(Blockfrost $blockfrost, string $network, string $unit): ?array
    {
        $chain = ChainSettings::current()->network($network);
        // A wallet network that reads no Network has no cache entry of its own.
        $key = '' === $chain ? '' : self::ASSET_CACHE_PREFIX . md5($chain . '|' . $unit);
        $cached = '' === $key ? false : get_transient($key);

        if (is_array($cached) && ! empty($cached)) {
            return $cached;
        }

        $data = $blockfrost->specificAsset($unit);

        if (200 !== $blockfrost->lastStatus()) {
            return null;
        }

        // Registry metadata missing now can still arrive, so that answer is kept only an hour.
        if ('' !== $key && ! empty($data)) {
            set_transient($key, $data, null === ($data['metadata'] ?? null) ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS);
        }

        return $data;
    }

    public function checkWalletAssets(string $stakeAddress, Profile $userProfile, Blockfrost $blockfrost): void
    {
        $this->syncAssetRoles($stakeAddress, $userProfile, $blockfrost);
    }

    /**
     * Leaves a role that delegation names too to syncDelegationRole(), so that one check never takes it
     * back here only to give it again there.
     *
     * @return bool Whether the assets give no reason to keep that role.
     */
    protected function syncAssetRoles(string $stakeAddress, Profile $userProfile, Blockfrost $blockfrost): bool
    {
        $assetAccess = $this->getAssetAccess();
        $assetAccessPolicyIds = array_column($assetAccess, 'id');
        $wantedPolicyIds = Collection::wantedPolicyIds($assetAccessPolicyIds);
        $network = $userProfile->connectedNetwork();
        $maxPages = max(1, (int) apply_filters('cardanopress_max_asset_pages', 20));
        $assets = [];
        $handles = [];
        $backed = [];
        $complete = true;
        $page = 1;

        do {
            $response = $blockfrost->associatedAssets($stakeAddress, $page);

            if (200 !== $blockfrost->lastStatus()) {
                $complete = false;
            }

            do_action('cardanopress_associated_assets', $stakeAddress, $response, $page);

            foreach ($response as $asset) {
                $matched = false;

                foreach ($wantedPolicyIds as $policyId) {
                    if (str_starts_with($asset['unit'], $policyId)) {
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    continue;
                }

                $data = $this->assetDetails($blockfrost, $network, $asset['unit']);

                if (null === $data) {
                    $complete = false;

                    continue;
                }

                if (empty($data)) {
                    continue;
                }

                do_action('cardanopress_associated_asset', $stakeAddress, $data, $asset);

                $collection = new Collection($data);
                $assets[] = $collection->filteredAsset((int) $asset['quantity']);
                $handles[] = $collection->grabHandle();

                foreach ($assetAccess as $access) {
                    if ($access['id'] === $data['policy_id']) {
                        $backed[] = $access['role'];
                    }
                }
            }

            $page++;
        } while (100 === count($response) && $page <= $maxPages);

        // Stopped at the page cap with more to read: the holdings are not fully known.
        if (100 === count($response)) {
            $complete = false;
        }

        $assets = array_filter($assets);
        $handles = array_filter($handles);

        $uaRole = (string) $this->application->option('ua_additional_role');
        $removable = array_diff(array_column($assetAccess, 'role'), [$uaRole]);

        $this->syncRolesFor($network, $userProfile, $backed, $removable, $complete);

        if (! in_array($userProfile->getFavoriteHandle(), $handles, true)) {
            $userProfile->saveFavoriteHandle('');
        }

        $userProfile->saveAssets($assets);
        $userProfile->saveHandles($handles);

        return ! $this->canHandleRoles($network) || ($complete && ! in_array($uaRole, $backed, true));
    }

    public function checkDelegationStatus(
        string $stakeAddress,
        string $queryNetwork,
        Profile $userProfile,
        Blockfrost $blockfrost
    ): void {
        $this->syncDelegationRole($stakeAddress, $queryNetwork, $userProfile, $blockfrost, false);
    }

    /** @param bool $assetsUnmet What syncAssetRoles() returned for the user in the same check. */
    protected function syncDelegationRole(
        string $stakeAddress,
        string $queryNetwork,
        Profile $userProfile,
        Blockfrost $blockfrost,
        bool $assetsUnmet
    ): void {
        $userProfile->saveAccountInfo($blockfrost->getAccountDetails($stakeAddress));

        $customRole = (string) $this->application->option('ua_additional_role');

        if ('' === $customRole) {
            return;
        }

        $poolIds = (array) $this->application->option('delegation_pool_id');
        $poolId = $poolIds[ChainSettings::current()->side($queryNetwork)] ?? null;
        $minimum = $this->application->option('ua_required_amount');
        $complete = true;
        $wanted = [];
        $page = 1;

        do {
            $response = $blockfrost->getAccountHistory($stakeAddress, $page, 'desc');

            if (200 !== $blockfrost->lastStatus()) {
                $complete = false;
            }

            do_action('cardanopress_account_history', $stakeAddress, $response, $page);

            $wanted = array_filter($response, function ($history) use ($poolId, $minimum) {
                return (
                    $history['pool_id'] === $poolId &&
                    NumberHelper::lovelaceToAda((int) $history['amount']) >= $minimum
                );
            });

            $page++;
        } while (empty($wanted) && 100 === count($response));

        $backed = false;

        if (! empty($wanted)) {
            $latest = $blockfrost->getEpochsLatest();

            if (200 !== $blockfrost->lastStatus()) {
                $complete = false;
            } elseif (
                ! empty($latest) &&
                count($wanted) >= $this->application->option('ua_required_epoch') &&
                $latest['epoch'] <= $wanted[array_key_first($wanted)]['active_epoch']
            ) {
                $backed = true;
            }
        }

        // A role shared with asset access can't be judged from delegation alone.
        $shared = in_array($customRole, array_column($this->getAssetAccess(), 'role'), true);

        $this->syncRolesFor(
            $queryNetwork,
            $userProfile,
            $backed ? [$customRole] : [],
            $shared && ! $assetsUnmet ? [] : [$customRole],
            $complete
        );
    }

    public function maybeRedirect(): void
    {
        if (is_user_logged_in()) {
            return;
        }

        $dashboardPage = $this->application->option('member_dashboard');
        $collectionPage = $this->application->option('member_collection');

        if (! $dashboardPage) {
            $dashboardPage = get_option('page_on_front');
        }

        global $wp;

        $currentLink = trailingslashit(home_url($wp->request));
        $dashboardLink = (string) get_permalink($dashboardPage);
        $collectionLink = (string) get_permalink($collectionPage);

        if ($currentLink === $collectionLink && $currentLink !== $dashboardLink) {
            wp_safe_redirect($dashboardLink);
            exit;
        }
    }
}
