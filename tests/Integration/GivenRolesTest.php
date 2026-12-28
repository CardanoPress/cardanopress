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
use PBWebDev\CardanoPress\ChainSettings;
use ReflectionProperty;
use Tests\LoadDependencies;
use Tests\OfflineChain;
use WP_UnitTestCase;
use WP_User;

/**
 * The wallet check takes back a role it gave once no role setting names it. Each check runs as WordPress
 * fires it, against a stubbed Chain Provider, with the settings as saved at that moment.
 */
class GivenRolesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const POLICY_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const ASSET_ACCESS = 'asset_access';
    private const DELEGATION = 'ua_additional_role';
    private const SIGN_IN = 'sign-in';
    private const HOURLY = 'hourly check';

    private bool $qualifies = true;
    private bool $readable = true;
    private TestHandler $errors;
    private ?Application $previous = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        $instance = new ReflectionProperty(Application::class, 'instance');

        if ($instance->isInitialized()) {
            $this->previous = $instance->getValue();
        }

        $this->qualifies = true;
        $this->readable = true;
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
        $this->save([]);
        (new CoreAction())->setupHooks();
    }

    public function tear_down(): void
    {
        OfflineChain::register();
        remove_role('cpt_vip');

        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    /** A wallet that holds the token and has delegated, or one that does neither. */
    private function answer(RequestInterface $request): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $unit = self::POLICY_ID . '41';
        $data = [];

        if (str_ends_with($path, '/addresses/assets')) {
            $data = $this->qualifies ? [['unit' => $unit, 'quantity' => '1']] : [];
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
            $data = $this->qualifies ? [['pool_id' => 'pool1abc', 'amount' => '5000000', 'active_epoch' => 500]] : [];
        } elseif (str_ends_with($path, '/epochs/latest')) {
            $data = ['epoch' => 400];
        }

        return Create::promiseFor(new Response($this->readable ? 200 : 500, [], (string) json_encode($data)));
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

    /** The setting names this role and nothing else does. Without a role, the rule is deleted or the setting cleared. */
    private function nameRole(string $setting, string $role): void
    {
        if ('' === $role) {
            $this->save([]);

            return;
        }

        $rule = [['id' => self::POLICY_ID, 'role' => $role]];

        $this->save([$setting => self::ASSET_ACCESS === $setting ? $rule : $role]);
    }

    private function giveEditorBy(string $setting, int $userId): void
    {
        $this->nameRole($setting, 'editor');
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor'], $userId);
    }

    /** A subscriber with a connected wallet, who also got Editor from this setting. */
    private function userGivenEditorBy(string $setting): int
    {
        $userId = $this->connectedUser();
        $this->giveEditorBy($setting, $userId);

        return $userId;
    }

    private function connectedUser(string ...$roles): int
    {
        $user = new WP_User(self::factory()->user->create(['role' => 'subscriber']));

        foreach ($roles as $role) {
            $user->add_role($role);
        }

        $this->moveTo($user->ID, 'mainnet');
        update_user_meta($user->ID, 'cardanopress_connected_wallet', 'addr1test');
        update_user_meta($user->ID, 'cardanopress_connected_stake', 'stake1test');

        return $user->ID;
    }

    private function moveTo(int $userId, string $network): void
    {
        update_user_meta($userId, 'cardanopress_connected_network', $network);
    }

    private function check(int $userId, string $check = self::SIGN_IN): void
    {
        if (self::SIGN_IN === $check) {
            $user = new WP_User($userId);

            do_action('wp_login', $user->user_login, $user);
        } else {
            do_action(CoreAction::RECHECK_HOOK);
        }

        $this->assertSame([], $this->errors->getRecords(), 'The check logged an error.');
    }

    /** @param string[] $roles */
    private function assertRoles(array $roles, int $userId): void
    {
        $this->assertEqualsCanonicalizing($roles, (new WP_User($userId))->roles);
    }

    /** @return array<string, array{string, string}> */
    public function for_settings_and_checks(): array
    {
        $cases = [];

        foreach ([self::ASSET_ACCESS, self::DELEGATION] as $setting) {
            foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                $cases[$setting . ', ' . $check] = [$setting, $check];
            }
        }

        return $cases;
    }

    /** @return array<string, array{string, string, string}> */
    public function for_corrections(): array
    {
        $cases = [];

        foreach ($this->for_settings_and_checks() as $name => $case) {
            $cases[$name . ', changed'] = [...$case, 'author'];
            $cases[$name . ', deleted'] = [...$case, ''];
        }

        return $cases;
    }

    /** @dataProvider for_corrections */
    public function test_a_given_role_is_taken_back_once_no_setting_names_it(
        string $setting,
        string $check,
        string $corrected
    ): void {
        $userId = $this->connectedUser();
        $this->nameRole($setting, 'editor');
        $this->check($userId, $check);
        $this->assertRoles(['subscriber', 'editor'], $userId);

        $this->nameRole($setting, $corrected);
        $this->check($userId, $check);

        $this->assertRoles(array_filter(['subscriber', $corrected]), $userId);
    }

    /** @dataProvider for_corrections */
    public function test_a_given_role_is_taken_back_while_the_wallet_cannot_be_read(
        string $setting,
        string $check,
        string $corrected
    ): void {
        $userId = $this->userGivenEditorBy($setting);

        $this->nameRole($setting, $corrected);
        $this->readable = false;
        $this->check($userId, $check);

        $this->assertRoles(['subscriber'], $userId);
    }

    /** @dataProvider for_corrections */
    public function test_a_given_role_is_taken_back_on_a_test_network(
        string $setting,
        string $check,
        string $corrected
    ): void {
        $userId = $this->userGivenEditorBy($setting);

        $this->nameRole($setting, $corrected);
        $this->moveTo($userId, 'testnet');
        $this->check($userId, $check);

        $this->assertRoles(['subscriber'], $userId);
    }

    /** @dataProvider for_checks_and_wallets */
    public function test_a_given_role_is_taken_back_after_its_rule_loses_the_policy_id(
        string $check,
        string $network,
        bool $readable
    ): void {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);

        $this->save(['asset_access' => [['id' => '', 'role' => 'editor']]]);
        $this->moveTo($userId, $network);
        $this->readable = $readable;
        $this->check($userId, $check);

        $this->assertRoles(['subscriber'], $userId);
    }

    /** @return array<string, array{string, string, bool}> */
    public function for_checks_and_wallets(): array
    {
        $cases = [];

        foreach ([self::SIGN_IN, self::HOURLY] as $check) {
            $cases[$check] = [$check, 'mainnet', true];
            $cases[$check . ', not readable'] = [$check, 'mainnet', false];
            $cases[$check . ', test network'] = [$check, 'testnet', true];
        }

        return $cases;
    }

    /** @dataProvider for_settings_and_checks */
    public function test_a_given_role_a_setting_still_names_goes_only_after_a_complete_read(
        string $setting,
        string $check
    ): void {
        $userId = $this->userGivenEditorBy($setting);
        $this->qualifies = false;

        $this->readable = false;
        $this->check($userId, $check);
        $this->assertRoles(['subscriber', 'editor'], $userId);

        $this->readable = true;
        $this->check($userId, $check);
        $this->assertRoles(['subscriber'], $userId);
    }

    /** Without a key for the wallet's network, the check does not run. */
    public function test_a_given_role_stays_without_an_api_key(): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);

        $this->save(['demeter_api_key' => ['mainnet' => '', 'preprod' => 'preprodKey']]);
        $this->check($userId);

        $this->assertRoles(['subscriber', 'editor'], $userId);
    }

    /** @dataProvider for_settings_and_checks */
    public function test_a_role_the_user_already_had_stays(string $setting, string $check): void
    {
        $userId = $this->connectedUser('editor');
        $this->nameRole($setting, 'editor');
        $this->check($userId, $check);
        $this->assertFalse(get_user_option(CoreAction::GIVEN_ROLES, $userId));

        $this->nameRole($setting, 'author');
        $this->check($userId, $check);

        $this->assertRoles(['subscriber', 'editor', 'author'], $userId);
    }

    /** @dataProvider for_settings_and_checks */
    public function test_a_given_role_an_admin_removed_and_gave_again_stays(string $setting, string $check): void
    {
        $userId = $this->userGivenEditorBy($setting);
        $user = new WP_User($userId);
        $user->remove_role('editor');
        $user->add_role('editor');

        $this->nameRole($setting, 'author');
        $this->check($userId, $check);

        $this->assertRoles(['subscriber', 'editor', 'author'], $userId);
    }

    /** The capability methods fire no role action, so only giving the role again tells core. */
    public function test_a_given_role_an_admin_gave_after_it_was_lost_stays(): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);
        $user = new WP_User($userId);
        $user->remove_cap('editor');
        $user->add_role('editor');

        $this->save([]);
        $this->check($userId);

        $this->assertRoles(['subscriber', 'editor'], $userId);
    }

    /** @dataProvider for_settings_and_checks */
    public function test_a_given_role_an_admin_set_stays(string $setting, string $check): void
    {
        $userId = $this->userGivenEditorBy($setting);
        (new WP_User($userId))->set_role('editor');

        $this->nameRole($setting, 'author');
        $this->check($userId, $check);

        $this->assertRoles(['editor', 'author'], $userId);
    }

    /** @dataProvider for_settings_and_checks */
    public function test_a_role_without_a_record_follows_the_setting_that_names_it(string $setting, string $check): void
    {
        $userId = $this->connectedUser('editor');
        $this->qualifies = false;

        $this->nameRole($setting, 'author');
        $this->check($userId, $check);
        $this->assertRoles(['subscriber', 'editor'], $userId);

        $this->nameRole($setting, 'editor');
        $this->check($userId, $check);
        $this->assertRoles(['subscriber'], $userId);
    }

    /** @return array<string, array{bool}> */
    public function for_user_objects(): array
    {
        return ['the user passed to it' => [true], 'a user object of its own' => [false]];
    }

    private function callbackGivingEditor(bool $throughPassedUser): callable
    {
        return static function (WP_User $user) use ($throughPassedUser): void {
            ($throughPassedUser ? $user : new WP_User($user->ID))->add_role('editor');
        };
    }

    /** @dataProvider for_user_objects */
    public function test_another_plugin_can_give_the_taken_role_back_in_the_same_check(bool $passed): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);
        $this->nameRole(self::ASSET_ACCESS, 'author');
        $giveBack = $this->callbackGivingEditor($passed);

        add_action('cardanopress_wallet_status_checks', $giveBack);
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor', 'author'], $userId);

        remove_action('cardanopress_wallet_status_checks', $giveBack);
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor', 'author'], $userId);
    }

    /** @dataProvider for_user_objects */
    public function test_a_role_another_plugin_gave_first_in_the_same_check_is_not_recorded(bool $passed): void
    {
        $userId = $this->connectedUser();
        $this->nameRole(self::ASSET_ACCESS, 'editor');
        $give = $this->callbackGivingEditor($passed);

        add_action('cardanopress_wallet_status_checks', $give);
        $this->check($userId);
        remove_action('cardanopress_wallet_status_checks', $give);
        $this->save([]);
        $this->check($userId);

        $this->assertRoles(['subscriber', 'editor'], $userId);
    }

    public function test_a_given_administrator_role_is_never_taken_back(): void
    {
        $userId = $this->connectedUser();
        $this->nameRole(self::ASSET_ACCESS, 'administrator');
        $this->check($userId);

        $this->nameRole(self::ASSET_ACCESS, 'author');
        $this->check($userId);

        $this->assertRoles(['subscriber', 'administrator', 'author'], $userId);
        $this->assertContains('administrator', (array) get_user_option(CoreAction::GIVEN_ROLES, $userId));
    }

    public function test_a_given_role_stays_while_it_is_the_default_role(): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);
        $this->save([]);

        update_option('default_role', 'editor');
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor'], $userId);

        update_option('default_role', 'subscriber');
        $this->check($userId);
        $this->assertRoles(['subscriber'], $userId);
    }

    public function test_the_manage_filter_keeps_given_roles_and_still_records_new_ones(): void
    {
        add_filter('cardanopress_manage_gated_roles', '__return_false');
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);
        (new WP_User($userId))->add_role('contributor');

        $this->save(['managed_roles' => ['contributor']]);
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor'], $userId);

        remove_filter('cardanopress_manage_gated_roles', '__return_false');
        $this->check($userId);
        $this->assertRoles(['subscriber'], $userId);
    }

    public function test_a_given_role_is_taken_back_once_the_site_registers_it_again(): void
    {
        add_role('cpt_vip', 'VIP');
        $userId = $this->connectedUser();
        $this->nameRole(self::ASSET_ACCESS, 'cpt_vip');
        $this->check($userId);
        $this->assertRoles(['subscriber', 'cpt_vip'], $userId);

        remove_role('cpt_vip');
        $this->check($userId);
        $this->nameRole(self::ASSET_ACCESS, 'author');
        $this->check($userId);
        add_role('cpt_vip', 'VIP');
        $this->assertRoles(['subscriber', 'cpt_vip', 'author'], $userId);

        $this->check($userId);
        $this->assertRoles(['subscriber', 'author'], $userId);
    }

    public function test_a_hand_given_role_stays_once_the_site_registers_it_again(): void
    {
        add_role('cpt_vip', 'VIP');
        $userId = $this->connectedUser('cpt_vip');
        $this->nameRole(self::ASSET_ACCESS, 'cpt_vip');

        remove_role('cpt_vip');
        $this->check($userId);
        $this->assertFalse(get_user_option(CoreAction::GIVEN_ROLES, $userId));

        $this->nameRole(self::ASSET_ACCESS, 'author');
        $this->check($userId);
        add_role('cpt_vip', 'VIP');
        $this->check($userId);
        $this->assertRoles(['subscriber', 'cpt_vip', 'author'], $userId);
    }

    /** @return array<string, array{mixed, string[]}> */
    public function for_damaged_records(): array
    {
        return [
            'text' => ['contributor', ['subscriber', 'contributor']],
            'a number' => [1, ['subscriber', 'contributor']],
            'entries that are no role names' => [[['contributor'], null, 7, '', 'contributor'], ['subscriber']],
        ];
    }

    /**
     * @dataProvider for_damaged_records
     * @param mixed $record
     * @param string[] $kept
     */
    public function test_a_damaged_record_does_not_stop_the_check($record, array $kept): void
    {
        $userId = $this->connectedUser('contributor');
        update_user_option($userId, CoreAction::GIVEN_ROLES, $record);

        $this->nameRole(self::ASSET_ACCESS, 'editor');
        $this->check($userId);
        $this->assertRoles([...$kept, 'editor'], $userId);

        $this->nameRole(self::ASSET_ACCESS, 'author');
        $this->check($userId);
        $this->assertRoles([...$kept, 'author'], $userId);
    }

    /** @return array<string, array{string, mixed}> */
    public function for_odd_role_actions(): array
    {
        $cases = [];

        foreach (['add_user_role', 'remove_user_role', 'set_user_role'] as $action) {
            foreach (['null' => null, 'empty' => '', 'a list' => ['editor']] as $name => $role) {
                $cases[$action . ', ' . $name] = [$action, $role];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider for_odd_role_actions
     * @param mixed $role
     */
    public function test_a_role_action_without_a_role_name_changes_nothing(string $action, $role): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);

        do_action($action, $userId, $role, []);

        $this->save([]);
        $this->check($userId);
        $this->assertRoles(['subscriber'], $userId);
    }

    public function test_a_role_changed_while_the_check_gives_another_is_not_recorded(): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);
        $takeOver = static function (int $userId, string $role): void {
            if ('author' === $role) {
                $user = new WP_User($userId);
                $user->remove_role('editor');
                $user->add_role('editor');
            }
        };

        add_action('add_user_role', $takeOver, 10, 2);
        $this->save([
            'asset_access' => [['id' => self::POLICY_ID, 'role' => 'editor']],
            'ua_additional_role' => 'author',
        ]);
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor', 'author'], $userId);
        remove_action('add_user_role', $takeOver);

        $this->save([]);
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor'], $userId);
    }

    public function test_the_record_is_deleted_when_it_becomes_empty(): void
    {
        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);
        $key = $GLOBALS['wpdb']->get_blog_prefix() . CoreAction::GIVEN_ROLES;
        $this->assertTrue(metadata_exists('user', $userId, $key));

        $this->save([]);
        $this->check($userId);

        $this->assertFalse(metadata_exists('user', $userId, $key));
    }

    public function test_each_site_of_a_network_keeps_its_own_record(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Needs a network.');
        }

        $userId = $this->userGivenEditorBy(self::ASSET_ACCESS);

        switch_to_blog(self::factory()->blog->create());
        add_user_to_blog(get_current_blog_id(), $userId, 'subscriber');
        $this->giveEditorBy(self::ASSET_ACCESS, $userId);

        // An admin takes the role over on this site only.
        $user = new WP_User($userId);
        $user->remove_role('editor');
        $user->add_role('editor');
        $this->nameRole(self::ASSET_ACCESS, 'author');
        $this->check($userId);
        $this->assertRoles(['subscriber', 'editor', 'author'], $userId);
        restore_current_blog();

        $this->assertRoles(['subscriber', 'editor'], $userId);
        $this->nameRole(self::ASSET_ACCESS, 'author');
        $this->check($userId);
        $this->assertRoles(['subscriber', 'author'], $userId);
    }
}
