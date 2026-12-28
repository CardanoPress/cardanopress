<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\TestHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\Actions\CoreAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Profile;
use ReflectionProperty;
use RuntimeException;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;
use WP_User;

/**
 * A role that an Asset Access rule and the Additional Role under Delegation User Access both name. The wallet
 * check judges it once, on both answers. Each check runs as WordPress fires it, against a stubbed Chain Provider.
 */
class SharedRoleTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const POLICY_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SIGN_IN = 'sign-in';
    private const HOURLY = 'hourly check';

    private const BOTH = 'both';
    private const ASSET = 'only Asset Access';
    private const DELEGATION = 'only delegation';
    private const NEITHER = 'neither';

    private const RECORDED = 'recorded';
    private const HELD = 'held without a record';
    private const NOT_HELD = 'not held';

    private const ASSETS_CALL = 'checkWalletAssets()';
    private const DELEGATION_CALL = 'checkDelegationStatus()';

    private const HAS = 'has the role';
    private const GONE = 'does not have the role';
    private const UNCHANGED = 'stays as it was';

    /** @var array<string, string> What the wallet with each stake address meets. */
    private array $wallets = [];
    /** @var string[] Ends of the paths that answer with an error. */
    private array $failing = [];
    /** @var string[] */
    private array $requests = [];
    /** @var string[] The requests that got an error. */
    private array $failed = [];
    /** @var string[] Changes of a role since the check started. */
    private array $changes = [];
    private TestHandler $errors;
    private CoreAction $core;
    private ?Application $previous = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        $instance = new ReflectionProperty(Application::class, 'instance');

        if ($instance->isInitialized()) {
            $this->previous = $instance->getValue();
        }

        $this->wallets = [];
        $this->failing = [];
        $this->requests = [];
        $this->failed = [];
        $this->changes = [];
        $this->errors = new TestHandler();

        $application = $this->getMockBuilder(Application::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['option', 'logger', 'getPluginFile'])
            ->getMock();
        $application->method('option')->willReturnCallback(
            static fn (string $key) => get_option(Admin::OPTION_KEY)[$key] ?? ''
        );
        $application->method('logger')->willReturnCallback(
            fn (string $channel) => new Logger($channel, 'actions' === $channel ? [$this->errors] : [new TestHandler()])
        );
        $application->method('getPluginFile')->willReturn(dirname(__DIR__, 2) . '/cardanopress.php');
        $instance->setValue(null, $application);

        ChainSettings::useHandler(fn (RequestInterface $request) => $this->answer($request));
        $this->share('editor');
        $this->core = new CoreAction();
        $this->core->setupHooks();

        foreach (['add_user_role' => '+', 'remove_user_role' => '-'] as $action => $sign) {
            add_action($action, function (int $userId, string $role) use ($sign): void {
                $this->changes[] = $sign . $role;
            }, 10, 2);
        }
    }

    public function tear_down(): void
    {
        OfflineChain::register();

        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    private function answer(RequestInterface $request): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $unit = self::POLICY_ID . '41';
        $data = [];
        $this->requests[] = $path;

        foreach ($this->failing as $end) {
            if (str_ends_with($path, $end)) {
                $this->failed[] = $path;

                return Create::promiseFor(new Response(500, [], '{}'));
            }
        }

        $meets = self::NEITHER;

        foreach ($this->wallets as $stake => $met) {
            if (false !== strpos($path, '/' . $stake . '/')) {
                $meets = $met;
            }
        }

        if (str_ends_with($path, '/addresses/assets')) {
            $holds = in_array($meets, [self::BOTH, self::ASSET], true);
            $data = $holds ? [['unit' => $unit, 'quantity' => '1']] : [];
        } elseif (str_ends_with($path, '/assets/' . $unit)) {
            $data = [
                'asset' => $unit,
                'policy_id' => self::POLICY_ID,
                'asset_name' => '41',
                'quantity' => '1',
                'onchain_metadata' => ['name' => 'A'],
                'metadata' => null,
            ];
        } elseif (str_ends_with($path, '/history')) {
            $delegates = in_array($meets, [self::BOTH, self::DELEGATION], true);
            $data = $delegates ? [['pool_id' => 'pool1abc', 'amount' => '5000000', 'active_epoch' => 500]] : [];
        } elseif (str_ends_with($path, '/epochs/latest')) {
            $data = ['epoch' => 400];
        }

        return Create::promiseFor(new Response(200, [], (string) json_encode($data)));
    }

    /** @param array<string, mixed> $roleSettings */
    private function save(array $roleSettings): void
    {
        update_option(Admin::OPTION_KEY, $roleSettings + [
            'chain_provider' => 'demeter',
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['mainnet' => 'mainnetKey', 'preprod' => 'preprodKey'],
            'policy_ids' => [],
            'managed_roles' => [],
            'asset_access' => [],
            'ua_additional_role' => '',
            'ua_required_amount' => 1,
            'ua_required_epoch' => 1,
            'delegation_pool_id' => ['mainnet' => 'pool1abc', 'testnet' => 'pool1abc'],
        ]);
    }

    private function share(string $role): void
    {
        $this->save(['asset_access' => [['id' => self::POLICY_ID, 'role' => $role]], 'ua_additional_role' => $role]);
    }

    private function stakeOf(int $userId): string
    {
        return 'stake1user' . $userId;
    }

    private function connectedUser(string $meets, string $start, string $role = 'editor'): int
    {
        $user = new WP_User(self::factory()->user->create(['role' => 'subscriber']));
        $this->wallets[$this->stakeOf($user->ID)] = $meets;

        if (self::NOT_HELD !== $start) {
            $user->add_role($role);
        }

        // Giving the role drops it from the record, so the record comes last.
        if (self::RECORDED === $start) {
            update_user_option($user->ID, CoreAction::GIVEN_ROLES, [$role]);
        }

        update_user_meta($user->ID, 'cardanopress_connected_network', 'mainnet');
        update_user_meta($user->ID, 'cardanopress_connected_wallet', 'addr1test');
        update_user_meta($user->ID, 'cardanopress_connected_stake', $this->stakeOf($user->ID));

        return $user->ID;
    }

    private function moveToTestNetwork(int $userId): void
    {
        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
    }

    private function check(int $userId, string $check): void
    {
        $this->changes = [];

        if (self::SIGN_IN === $check) {
            $user = new WP_User($userId);

            do_action('wp_login', $user->user_login, $user);
        } else {
            do_action(CoreAction::RECHECK_HOOK);
        }

        $this->assertSame([], $this->errors->getRecords(), 'The check logged an error.');
    }

    private function assertHasRole(bool $expected, int $userId, string $role = 'editor'): void
    {
        $this->assertSame($expected, in_array($role, (new WP_User($userId))->roles, true), 'Has ' . $role);
    }

    private function assertRecorded(bool $expected, int $userId, string $role = 'editor'): void
    {
        $record = (array) get_user_option(CoreAction::GIVEN_ROLES, $userId);

        $this->assertSame($expected, in_array($role, $record, true), 'Recorded ' . $role);
    }

    /** @return array<string, array{string, string[], string, string, string}> */
    public function for_wallets_and_reads(): array
    {
        $details = '/assets/' . self::POLICY_ID . '41';
        $rows = [
            ['every read answers', [], self::HAS, self::HAS, self::HAS, self::GONE],
            [
                'the asset read fails',
                ['/addresses/assets'],
                self::HAS,
                self::UNCHANGED,
                self::HAS,
                self::UNCHANGED,
            ],
            ['the asset details read fails', [$details], self::HAS, self::UNCHANGED, self::HAS, self::GONE],
            ['the history read fails', ['/history'], self::HAS, self::HAS, self::UNCHANGED, self::UNCHANGED],
            ['the latest epoch read fails', ['/epochs/latest'], self::HAS, self::HAS, self::UNCHANGED, self::GONE],
            ['every read fails', [''], self::UNCHANGED, self::UNCHANGED, self::UNCHANGED, self::UNCHANGED],
        ];
        $cases = [];

        foreach ($rows as [$reads, $failing, $both, $asset, $delegation, $neither]) {
            $outcomes = [
                self::BOTH => $both,
                self::ASSET => $asset,
                self::DELEGATION => $delegation,
                self::NEITHER => $neither,
            ];

            foreach ($outcomes as $meets => $outcome) {
                foreach ([self::RECORDED, self::HELD, self::NOT_HELD] as $start) {
                    foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                        $name = implode(', ', ['meets ' . $meets, $reads, $start, $check]);
                        $cases[$name] = [$meets, $failing, $start, $check, $outcome];
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * @dataProvider for_wallets_and_reads
     * @param string[] $failing
     */
    public function test_the_shared_role_follows_both_answers(
        string $meets,
        array $failing,
        string $start,
        string $check,
        string $outcome
    ): void {
        $userId = $this->connectedUser($meets, $start);
        $this->failing = $failing;

        $this->check($userId, $check);

        $this->assertOutcome($outcome, $start, $userId);
        // Only a read that failed can leave the answer open.
        $this->assertTrue(self::UNCHANGED !== $outcome || [] !== $this->failed);
    }

    private function assertOutcome(string $outcome, string $start, int $userId): void
    {
        $held = self::NOT_HELD !== $start;

        if (self::UNCHANGED === $outcome) {
            $this->assertHasRole($held, $userId);
            $this->assertRecorded(self::RECORDED === $start, $userId);
            $this->assertSame([], $this->changes);

            return;
        }

        $has = self::HAS === $outcome;
        $this->assertHasRole($has, $userId);
        // A role someone else gave is never recorded; one the check gives is.
        $this->assertRecorded($has && self::HELD !== $start, $userId);

        if ($has) {
            $this->assertSame($held ? [] : ['+editor'], $this->changes);
        } else {
            $this->assertSame($held ? ['-editor'] : [], $this->changes);
        }
    }

    /** @return array<string, array{string, string[], string, string}> */
    public function for_test_network_wallets(): array
    {
        $cases = [];

        foreach ($this->for_wallets_and_reads() as $name => [$meets, $failing, $start, $check]) {
            $cases[$name] = [$meets, $failing, $start, $check];
        }

        return $cases;
    }

    /**
     * @dataProvider for_test_network_wallets
     * @param string[] $failing
     */
    public function test_a_test_network_wallet_never_has_the_shared_role(
        string $meets,
        array $failing,
        string $start,
        string $check
    ): void {
        $userId = $this->connectedUser($meets, $start);
        $this->moveToTestNetwork($userId);
        $this->failing = $failing;

        $this->check($userId, $check);

        $this->assertOutcome(self::GONE, $start, $userId);
    }

    /**
     * @dataProvider for_wallets_and_reads
     * @param string[] $failing
     */
    public function test_an_allowed_test_network_follows_the_mainnet_rules(
        string $meets,
        array $failing,
        string $start,
        string $check,
        string $outcome
    ): void {
        add_filter('cardanopress_allow_testnet_roles', '__return_true');
        $userId = $this->connectedUser($meets, $start);
        $this->moveToTestNetwork($userId);
        $this->failing = $failing;

        $this->check($userId, $check);

        $this->assertOutcome($outcome, $start, $userId);
        // Only a read that failed can leave the answer open.
        $this->assertTrue(self::UNCHANGED !== $outcome || [] !== $this->failed);
    }

    /** On the object that also runs the checks, so nothing may be left over from one. */
    private function call(string $method, int $userId, string $network = 'mainnet'): void
    {
        $this->changes = [];
        $stake = $this->stakeOf($userId);
        $profile = new Profile(new WP_User($userId));

        if (self::ASSETS_CALL === $method) {
            $this->core->checkWalletAssets($stake, $profile, new Blockfrost($network));
        } else {
            $this->core->checkDelegationStatus($stake, $network, $profile, new Blockfrost($network));
        }
    }

    /** @return array<string, array{string, string, string, string}> */
    public function for_direct_calls(): array
    {
        $rows = [
            [self::ASSETS_CALL, self::ASSET, self::HAS],
            [self::ASSETS_CALL, self::DELEGATION, self::UNCHANGED],
            [self::ASSETS_CALL, self::NEITHER, self::UNCHANGED],
            [self::DELEGATION_CALL, self::DELEGATION, self::HAS],
            [self::DELEGATION_CALL, self::ASSET, self::UNCHANGED],
            [self::DELEGATION_CALL, self::NEITHER, self::UNCHANGED],
        ];
        $cases = [];

        foreach ($rows as [$method, $meets, $outcome]) {
            foreach ([self::RECORDED, self::HELD, self::NOT_HELD] as $start) {
                $cases[implode(', ', [$method, 'meets ' . $meets, $start])] = [$method, $meets, $start, $outcome];
            }
        }

        return $cases;
    }

    /** @dataProvider for_direct_calls */
    public function test_a_direct_call_only_gives_the_shared_role(
        string $method,
        string $meets,
        string $start,
        string $outcome
    ): void {
        $userId = $this->connectedUser($meets, $start);

        $this->call($method, $userId);

        $this->assertOutcome($outcome, $start, $userId);
    }

    /** @dataProvider for_direct_calls */
    public function test_a_direct_call_leaves_the_shared_role_alone_on_a_test_network(
        string $method,
        string $meets,
        string $start
    ): void {
        $userId = $this->connectedUser($meets, $start);
        $this->moveToTestNetwork($userId);

        $this->call($method, $userId, 'testnet');

        $this->assertOutcome(self::UNCHANGED, $start, $userId);
    }

    /** @return array<string, array{string}> */
    public function for_networks(): array
    {
        return ['mainnet' => ['mainnet'], 'a test network' => ['testnet']];
    }

    /** @dataProvider for_networks */
    public function test_direct_calls_in_a_row_leave_the_shared_role(string $network): void
    {
        $userId = $this->connectedUser(self::NEITHER, self::HELD);
        update_user_meta($userId, 'cardanopress_connected_network', $network);

        $this->call(self::ASSETS_CALL, $userId, $network);
        $this->call(self::DELEGATION_CALL, $userId, $network);
        $this->assertHasRole(true, $userId);

        $this->check($userId, self::SIGN_IN);
        $this->assertHasRole(false, $userId);
    }

    /** The user's next check stops once their assets are read and before their delegation is. */
    private function interruptNextCheck(int $userId): callable
    {
        $stop = static function ($check, $id, string $key) use ($userId) {
            if ($userId === (int) $id && 'cardanopress_account_info' === $key) {
                throw new RuntimeException('Stopped between the halves.');
            }

            return $check;
        };

        add_filter('update_user_metadata', $stop, 10, 3);

        return $stop;
    }

    private function assertStoppedBetweenTheHalves(int $userId): void
    {
        $errors = array_column($this->errors->getRecords(), 'message');
        $this->assertSame(['Stopped between the halves.'], $errors);

        $path = '/accounts/' . $this->stakeOf($userId) . '/';
        $read = array_filter($this->requests, static fn (string $request) => false !== strpos($request, $path));
        $this->assertCount(1, $read);
        $this->assertStringEndsWith('/addresses/assets', (string) reset($read));
        $this->assertSame([], $this->failed);
    }

    /** @return array<string, array{string, string, string}> */
    public function for_the_second_user(): array
    {
        $outcomes = [
            self::BOTH => self::HAS,
            self::ASSET => self::HAS,
            self::DELEGATION => self::HAS,
            self::NEITHER => self::GONE,
        ];
        $cases = [];

        foreach ($outcomes as $meets => $outcome) {
            foreach ([self::HELD, self::NOT_HELD] as $start) {
                $cases['meets ' . $meets . ', ' . $start] = [$meets, $start, $outcome];
            }
        }

        return $cases;
    }

    /** @dataProvider for_the_second_user */
    public function test_an_interrupted_check_does_not_affect_the_next_user(
        string $meets,
        string $start,
        string $outcome
    ): void {
        $first = $this->connectedUser(self::NEITHER, self::HELD);
        $second = $this->connectedUser($meets, $start);
        // The longest ago checked goes first.
        update_user_meta($first, CoreAction::CHECKED_META, 1);
        update_user_meta($second, CoreAction::CHECKED_META, 2);
        $this->interruptNextCheck($first);
        $this->changes = [];

        do_action(CoreAction::RECHECK_HOOK);

        $this->assertStringContainsString('/' . $this->stakeOf($first) . '/', $this->requests[0]);
        $this->assertStoppedBetweenTheHalves($first);
        $this->assertHasRole(true, $first);
        $this->assertOutcome($outcome, $start, $second);
    }

    /** @return array<string, array{bool, bool}> */
    public function for_calls_after_a_check(): array
    {
        return [
            'interrupted check, the same user' => [true, true],
            'interrupted check, another user' => [true, false],
            'completed check, the same user' => [false, true],
            'completed check, another user' => [false, false],
        ];
    }

    /** @dataProvider for_calls_after_a_check */
    public function test_a_direct_call_after_a_check_leaves_the_shared_role(bool $interrupted, bool $sameUser): void
    {
        $checked = $this->connectedUser(self::NEITHER, self::HELD);

        if ($interrupted) {
            $stop = $this->interruptNextCheck($checked);
            do_action(CoreAction::RECHECK_HOOK);
            remove_filter('update_user_metadata', $stop);
            $this->assertStoppedBetweenTheHalves($checked);
        } else {
            $this->check($checked, self::HOURLY);
            $this->assertHasRole(false, $checked);
        }

        $called = $sameUser ? $checked : $this->connectedUser(self::NEITHER, self::HELD);
        (new WP_User($called))->add_role('editor');

        $this->call(self::DELEGATION_CALL, $called);

        $this->assertHasRole(true, $called);
        $this->assertSame([], $this->changes);
    }

    /** @return array<string, array{string, string, string}> */
    public function for_protected_roles(): array
    {
        $cases = [];

        foreach (['administrator', 'editor'] as $role) {
            foreach (['mainnet', 'testnet'] as $network) {
                foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                    $cases[implode(', ', [$role, $network, $check])] = [$role, $network, $check];
                }
            }
        }

        return $cases;
    }

    /** @dataProvider for_protected_roles */
    public function test_administrator_and_the_default_role_stay(string $role, string $network, string $check): void
    {
        update_option('default_role', 'administrator' === $role ? 'subscriber' : $role);
        $this->share($role);
        $userId = $this->connectedUser(self::NEITHER, self::RECORDED, $role);
        update_user_meta($userId, 'cardanopress_connected_network', $network);

        $this->check($userId, $check);

        $this->assertHasRole(true, $userId, $role);
        $this->assertRecorded(true, $userId, $role);
        $this->assertSame([], $this->changes);
    }

    /** @dataProvider for_networks */
    public function test_the_manage_filter_keeps_the_shared_role_until_it_ends(string $network): void
    {
        $userId = $this->connectedUser(self::NEITHER, self::RECORDED);
        update_user_meta($userId, 'cardanopress_connected_network', $network);

        add_filter('cardanopress_manage_gated_roles', '__return_false');
        $this->check($userId, self::SIGN_IN);
        $this->assertOutcomeOfFilter(true, $userId);

        remove_filter('cardanopress_manage_gated_roles', '__return_false');
        $this->check($userId, self::SIGN_IN);
        $this->assertOutcomeOfFilter(false, $userId);
    }

    private function assertOutcomeOfFilter(bool $kept, int $userId): void
    {
        $this->assertHasRole($kept, $userId);
        $this->assertRecorded($kept, $userId);
        $this->assertSame($kept ? [] : ['-editor'], $this->changes);
    }

    /** @return array<string, array{array<string, mixed>, string, bool, string}> */
    public function for_settings_no_longer_shared(): array
    {
        $rule = ['asset_access' => [['id' => self::POLICY_ID, 'role' => 'editor']]];
        $changed = ['asset_access' => [['id' => self::POLICY_ID, 'role' => 'author']]];
        $rows = [
            'Additional Role cleared' => [$rule, self::DELEGATION, false],
            'Additional Role changed' => [$rule + ['ua_additional_role' => 'author'], self::DELEGATION, true],
            'rule deleted' => [['ua_additional_role' => 'editor'], self::ASSET, false],
            'rule changed' => [$changed + ['ua_additional_role' => 'editor'], self::ASSET, true],
            'rule without its Policy ID' => [
                ['asset_access' => [['id' => '', 'role' => 'editor']], 'ua_additional_role' => 'editor'],
                self::ASSET,
                false,
            ],
        ];
        $cases = [];

        foreach ($rows as $name => $row) {
            foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                $cases[$name . ', ' . $check] = [...$row, $check];
            }
        }

        return $cases;
    }

    /**
     * The role then follows the setting that still names it, which the user does not meet.
     *
     * @dataProvider for_settings_no_longer_shared
     * @param array<string, mixed> $settings
     */
    public function test_a_role_no_longer_shared_follows_the_setting_that_names_it(
        array $settings,
        string $meets,
        bool $getsAuthor,
        string $check
    ): void {
        $userId = $this->connectedUser($meets, self::RECORDED);
        $this->check($userId, $check);
        $this->assertHasRole(true, $userId);

        $this->save($settings);
        $this->check($userId, $check);

        $this->assertHasRole(false, $userId);
        $this->assertRecorded(false, $userId);
        $this->assertHasRole($getsAuthor, $userId, 'author');
    }
}
