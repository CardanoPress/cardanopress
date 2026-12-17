<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Actions\CoreAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Profile;
use ReflectionMethod;
use ReflectionProperty;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;
use WP_User;

/**
 * With the Chain Provider unreachable, a recheck run or a sign-in sends two requests in all, the reads of an
 * extension through core included, and removes no role.
 */
class UnreachableChainProviderTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const ROLES = ['cpt_managed', 'cpt_holder', 'cpt_delegator'];

    /** @var array<int, mixed> The delay option of each request that reached the handler, in order. */
    private array $delays = [];
    /** @var array<int, array{int, string}> The status and error of each read the extension made, in order. */
    private array $extensionReads = [];
    /** @var Blockfrost[] The instance core read through for each user, in order. */
    private array $coreReads = [];
    private ?Application $previous = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        $instance = new ReflectionProperty(Application::class, 'instance');

        if ($instance->isInitialized()) {
            $this->previous = $instance->getValue();
        }

        foreach (self::ROLES as $role) {
            add_role($role, $role);
        }

        update_option(Admin::OPTION_KEY, [
            'chain_provider' => 'demeter',
            'demeter_api_key' => ['mainnet' => 'blockfrostMainnetKey'],
            'policy_ids' => [],
            'managed_roles' => ['cpt_managed'],
            'asset_access' => [['id' => str_repeat('a', 56), 'role' => 'cpt_holder']],
            'ua_additional_role' => 'cpt_delegator',
            'delegation_pool_id' => ['mainnet' => 'pool1abc', 'testnet' => ''],
        ]);

        $application = new Application(CARDANOPRESS_FILE);
        $admin = (new ReflectionProperty(Application::class, 'admin'))->getValue($application);
        $fields = [
            'chainProviderFields',
            'demeterFields',
            'poolDelegationFields',
            'assetsPolicyFields',
            'userAccessFields',
            'assetAccessFields',
            'managedRoleFields',
        ];

        foreach ($fields as $method) {
            (new ReflectionMethod(Admin::class, $method))->invoke($admin);
        }

        (new CoreAction())->setupHooks();

        $this->delays = [];
        $this->extensionReads = [];
        $this->coreReads = [];
        $delays = &$this->delays;
        $extensionReads = &$this->extensionReads;
        $coreReads = &$this->coreReads;

        ChainSettings::useHandler(static function (RequestInterface $request, array $options) use (&$delays) {
            $delays[] = $options['delay'] ?? null;

            return Create::rejectionFor(new ConnectException('cURL error 28: Connection timed out', $request));
        });

        // An extension that reads through core, as ISPO does.
        add_action(
            'cardanopress_wallet_status_checks',
            static function (WP_User $user, Blockfrost $blockfrost) use (&$extensionReads, &$coreReads): void {
                $profile = new Profile($user);
                $own = new Blockfrost($profile->connectedNetwork());
                $own->getAccountDetails($profile->connectedStake());
                $extensionReads[] = [$own->lastStatus(), (string) $own->getResponse('error')];
                $coreReads[] = $blockfrost;
            },
            10,
            2
        );
    }

    public function tear_down(): void
    {
        OfflineChain::register();

        foreach (self::ROLES as $role) {
            remove_role($role);
        }

        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    private function connectedUser(int $index): WP_User
    {
        $user = new WP_User(self::factory()->user->create(['role' => 'subscriber']));
        $profile = new Profile($user);
        $profile->saveNetwork('mainnet');
        $profile->saveWallet('addr1wallet' . $index);
        $profile->saveStake('stake1address' . $index);

        foreach (self::ROLES as $role) {
            $user->add_role($role);
        }

        return $user;
    }

    /** @param string[] $roles */
    private function assertKeepsRoles(WP_User $user, array $roles): void
    {
        $kept = (new WP_User($user->ID))->roles;

        foreach ($roles as $role) {
            $this->assertContains($role, $kept, 'user ' . $user->ID);
        }
    }

    public function test_a_recheck_run_stops_after_two_requests(): void
    {
        $users = [$this->connectedUser(1), $this->connectedUser(2), $this->connectedUser(3)];

        do_action(CoreAction::RECHECK_HOOK);

        $this->assertSame([null, 1000], $this->delays);
        $this->assertCount(3, $this->extensionReads);
        $this->assertSame(500, $this->extensionReads[0][0]);
        $this->assertStringContainsString('cURL error 28', $this->extensionReads[0][1]);

        foreach (array_slice($this->extensionReads, 1) as [$status, $error]) {
            $this->assertSame(500, $status);
            $this->assertStringContainsString('could not be reached earlier in this request', $error);
        }

        $this->assertCount(3, $this->coreReads);

        foreach ($this->coreReads as $blockfrost) {
            $this->assertSame(500, $blockfrost->lastStatus());
            $this->assertStringContainsString(
                'could not be reached earlier in this request',
                (string) $blockfrost->getResponse('error')
            );
        }

        foreach ($users as $user) {
            $this->assertKeepsRoles($user, self::ROLES);
        }
    }

    /** Sign-in drops managed roles before any read, for their plugins to grant again; that is not this. */
    public function test_a_sign_in_stops_after_two_requests(): void
    {
        $user = $this->connectedUser(1);

        do_action('wp_login', $user->user_login, $user);

        $this->assertSame([null, 1000], $this->delays);
        $this->assertCount(1, $this->coreReads);
        $this->assertSame(500, $this->coreReads[0]->lastStatus());
        $this->assertKeepsRoles($user, ['cpt_holder', 'cpt_delegator']);
    }
}
