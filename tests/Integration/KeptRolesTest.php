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
 * Roles that another plugin keeps through cardanopress_kept_roles, for users who meet no role setting.
 * Each check runs as WordPress fires it, against a stubbed Chain Provider.
 */
class KeptRolesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const FILTER = 'cardanopress_kept_roles';
    private const POLICY_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SIGN_IN = 'sign-in';
    private const HOURLY = 'hourly check';

    private const ASSET_ACCESS = 'Asset Access';
    private const DELEGATION = 'Additional Role';
    private const BOTH = 'both settings';

    private const TWO_RULES = 'two Asset Access rules';
    private const ONE_EACH = 'one role in each setting';

    private const RECORDED = 'recorded';
    private const HELD = 'held without a record';

    private bool $readable = true;
    private int $assetPages = 1;
    /** @var array<int, array{mixed, WP_User}> What each call of the filter was given. */
    private array $asked = [];
    /** @var string[] Changes of a role since the check started. */
    private array $changes = [];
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

        $this->readable = true;
        $this->assetPages = 1;
        $this->asked = [];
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
        (new CoreAction())->setupHooks();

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

    /** A wallet that holds only tokens no rule names, on full pages up to the last, and has never delegated. */
    private function answer(RequestInterface $request): PromiseInterface
    {
        $data = [];

        if (str_ends_with($request->getUri()->getPath(), '/addresses/assets')) {
            parse_str($request->getUri()->getQuery(), $query);

            $isFull = (int) ($query['page'] ?? 1) < $this->assetPages;
            $data = array_fill(0, $isFull ? 100 : 1, ['unit' => str_repeat('d', 56) . '41', 'quantity' => '1']);
        }

        return Create::promiseFor(new Response($this->readable ? 200 : 500, [], (string) json_encode($data)));
    }

    /** @param string[] $assetRoles A rule for each. */
    private function nameRoles(array $assetRoles, string $additionalRole): void
    {
        $rules = array_map(static fn (string $role) => ['id' => self::POLICY_ID, 'role' => $role], $assetRoles);

        update_option(Admin::OPTION_KEY, [
            'chain_provider' => 'demeter',
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['mainnet' => 'mainnetKey', 'preprod' => 'preprodKey'],
            'policy_ids' => [],
            'managed_roles' => [],
            'asset_access' => $rules,
            'ua_additional_role' => $additionalRole,
            'ua_required_amount' => 1,
            'ua_required_epoch' => 1,
            'delegation_pool_id' => ['mainnet' => 'pool1abc', 'testnet' => 'pool1abc'],
        ]);
    }

    private function nameEditorIn(string $setting): void
    {
        $this->nameRoles(
            self::DELEGATION === $setting ? [] : ['editor'],
            self::ASSET_ACCESS === $setting ? '' : 'editor'
        );
    }

    /** @param string[] $roles */
    private function connectedUser(array $roles, string $start = self::HELD): int
    {
        $user = new WP_User(self::factory()->user->create(['role' => 'subscriber']));

        foreach ($roles as $role) {
            $user->add_role($role);
        }

        // Giving a role drops it from the record, so the record comes last.
        if (self::RECORDED === $start) {
            update_user_option($user->ID, CoreAction::GIVEN_ROLES, $roles);
        }

        update_user_meta($user->ID, 'cardanopress_connected_network', 'mainnet');
        update_user_meta($user->ID, 'cardanopress_connected_wallet', 'addr1test');
        update_user_meta($user->ID, 'cardanopress_connected_stake', 'stake1user' . $user->ID);

        return $user->ID;
    }

    /** @param callable(mixed, WP_User): mixed $answer */
    private function answerFilter(callable $answer): void
    {
        remove_all_filters(self::FILTER);
        add_filter(self::FILTER, function ($roles, WP_User $user) use ($answer) {
            $this->asked[] = [$roles, $user];

            return $answer($roles, $user);
        }, 10, 2);
    }

    private function check(int $userId, string $check): void
    {
        $this->asked = [];
        $this->changes = [];

        if (self::SIGN_IN === $check) {
            $user = new WP_User($userId);

            do_action('wp_login', $user->user_login, $user);
        } else {
            do_action(CoreAction::RECHECK_HOOK);
        }

        // The hourly check logs what a callback or a bad answer throws, and moves on.
        $this->assertSame([], $this->errors->getRecords(), 'The check logged an error.');
    }

    /** @param string[] $roles Besides Subscriber. */
    private function assertRoles(array $roles, int $userId): void
    {
        $this->assertEqualsCanonicalizing(['subscriber', ...$roles], (new WP_User($userId))->roles);
    }

    /** @param string[] $roles */
    private function assertRecord(array $roles, int $userId): void
    {
        $this->assertSame($roles, get_user_option(CoreAction::GIVEN_ROLES, $userId) ?: []);
    }

    /** @return array<string, array{string, string}> */
    public function for_settings_and_checks(): array
    {
        $cases = [];

        foreach ([self::ASSET_ACCESS, self::DELEGATION, self::BOTH] as $setting) {
            foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                $cases[$setting . ', ' . $check] = [$setting, $check];
            }
        }

        return $cases;
    }

    /** @return array<string, array{string, string, string}> */
    public function for_held_roles(): array
    {
        $cases = [];

        foreach ($this->for_settings_and_checks() as $name => $case) {
            foreach ([self::RECORDED, self::HELD] as $start) {
                $cases[$name . ', ' . $start] = [...$case, $start];
            }
        }

        return $cases;
    }

    /** @dataProvider for_held_roles */
    public function test_a_kept_role_stays_until_the_callback_stops_keeping_it(
        string $setting,
        string $check,
        string $start
    ): void {
        $this->nameEditorIn($setting);
        $userId = $this->connectedUser(['editor'], $start);

        $this->answerFilter(static fn () => ['editor']);
        $this->check($userId, $check);

        $this->assertRoles(['editor'], $userId);
        $this->assertRecord(self::RECORDED === $start ? ['editor'] : [], $userId);
        $this->assertSame([], $this->changes);

        $this->answerFilter(static fn () => []);
        $this->check($userId, $check);

        $this->assertRoles([], $userId);
        $this->assertRecord([], $userId);
        $this->assertSame(['-editor'], $this->changes);
    }

    /** @return array<string, array{string, string, string}> */
    public function for_one_kept_role(): array
    {
        $cases = [];

        foreach ([self::TWO_RULES, self::ONE_EACH] as $named) {
            foreach (['editor', 'author'] as $kept) {
                foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                    $cases[implode(', ', [$named, $kept . ' kept', $check])] = [$named, $kept, $check];
                }
            }
        }

        return $cases;
    }

    private function nameEditorAndAuthor(string $named): void
    {
        if (self::TWO_RULES === $named) {
            $this->nameRoles(['editor', 'author'], '');
        } else {
            $this->nameRoles(['editor'], 'author');
        }
    }

    /** @dataProvider for_one_kept_role */
    public function test_only_the_kept_role_stays(string $named, string $kept, string $check): void
    {
        $this->nameEditorAndAuthor($named);
        $userId = $this->connectedUser(['editor', 'author'], self::RECORDED);
        $this->answerFilter(static fn () => [$kept]);

        $this->check($userId, $check);

        $this->assertRoles([$kept], $userId);
        $this->assertRecord([$kept], $userId);
        $this->assertSame(['editor' === $kept ? '-author' : '-editor'], $this->changes);
    }

    /** @return array<string, array{string}> */
    public function for_checks(): array
    {
        return [self::SIGN_IN => [self::SIGN_IN], self::HOURLY => [self::HOURLY]];
    }

    /** @dataProvider for_one_kept_role */
    public function test_a_kept_role_the_user_lacks_is_not_given(string $named, string $kept, string $check): void
    {
        // The user holds only the other role, so that the filter is applied.
        $held = 'editor' === $kept ? 'author' : 'editor';
        $this->nameEditorAndAuthor($named);
        $userId = $this->connectedUser([$held]);
        $this->answerFilter(static fn () => [$kept, 'contributor']);

        $this->check($userId, $check);

        $this->assertCount(1, $this->asked);
        $this->assertRoles([], $userId);
        $this->assertRecord([], $userId);
        $this->assertSame(['-' . $held], $this->changes);
    }

    /** @dataProvider for_held_roles */
    public function test_a_role_cannot_be_kept_where_roles_are_not_handled(
        string $setting,
        string $check,
        string $start
    ): void {
        $this->nameEditorIn($setting);
        $userId = $this->connectedUser(['editor'], $start);
        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
        $this->answerFilter(static fn () => ['editor']);

        $this->check($userId, $check);

        $this->assertSame([], $this->asked);
        $this->assertRoles([], $userId);
        $this->assertRecord([], $userId);
        $this->assertSame(['-editor'], $this->changes);
    }

    /** @dataProvider for_held_roles */
    public function test_a_role_can_be_kept_on_an_allowed_test_network(
        string $setting,
        string $check,
        string $start
    ): void {
        add_filter('cardanopress_allow_testnet_roles', '__return_true');
        $this->nameEditorIn($setting);
        $userId = $this->connectedUser(['editor'], $start);
        update_user_meta($userId, 'cardanopress_connected_network', 'testnet');
        $this->answerFilter(static fn () => ['editor']);

        $this->check($userId, $check);

        $this->assertRoles(['editor'], $userId);
        $this->assertRecord(self::RECORDED === $start ? ['editor'] : [], $userId);
        $this->assertSame([], $this->changes);
    }

    /** @dataProvider for_checks */
    public function test_a_recorded_role_no_setting_names_cannot_be_kept(string $check): void
    {
        $this->nameRoles([], '');
        $userId = $this->connectedUser(['editor'], self::RECORDED);
        $this->answerFilter(static fn () => ['editor']);

        $this->check($userId, $check);

        $this->assertSame([], $this->asked);
        $this->assertRoles([], $userId);
        $this->assertRecord([], $userId);
        $this->assertSame(['-editor'], $this->changes);
    }

    /** @return array<string, array{mixed, string[], string, string}> */
    public function for_unusual_answers(): array
    {
        $rows = [
            'null' => [null, []],
            'a string naming the role' => ['editor', []],
            'true' => [true, []],
            'bad entries beside the role' => [[['editor', 'author'], 5, 'editor'], ['editor']],
            'bad entries under other keys' => [
                [7 => ['author'], 'x' => 0, 3 => '', 'y' => null, 'z' => true, 12 => 'editor'],
                ['editor'],
            ],
            'only bad entries' => [[['editor'], 5, '', null, true], []],
        ];
        $cases = [];

        foreach ($rows as $name => $row) {
            foreach ([self::TWO_RULES, self::ONE_EACH] as $named) {
                foreach ([self::SIGN_IN, self::HOURLY] as $check) {
                    $cases[implode(', ', [$name, $named, $check])] = [...$row, $named, $check];
                }
            }
        }

        return $cases;
    }

    /**
     * @dataProvider for_unusual_answers
     * @param mixed $answer
     * @param string[] $kept
     */
    public function test_only_role_names_in_a_list_are_kept($answer, array $kept, string $named, string $check): void
    {
        $this->nameEditorAndAuthor($named);
        $userId = $this->connectedUser(['editor', 'author'], self::RECORDED);
        $this->answerFilter(static fn () => $answer);

        $this->check($userId, $check);

        $this->assertNotSame([], $this->asked);
        $this->assertRoles($kept, $userId);
        $this->assertRecord($kept, $userId);
        $this->assertSame([] === $kept ? ['-editor', '-author'] : ['-author'], $this->changes);
    }

    /** @dataProvider for_settings */
    public function test_a_role_kept_for_one_user_is_taken_from_the_next(string $setting): void
    {
        $this->nameEditorIn($setting);
        $first = $this->connectedUser(['editor']);
        $second = $this->connectedUser(['editor']);
        // The longest ago checked goes first.
        update_user_meta($first, CoreAction::CHECKED_META, 1);
        update_user_meta($second, CoreAction::CHECKED_META, 2);
        $this->answerFilter(static fn ($roles, WP_User $user) => $first === $user->ID ? ['editor'] : $roles);

        $this->check($first, self::HOURLY);

        $this->assertSame([$first, $second], array_map(static fn (array $call) => $call[1]->ID, $this->asked));
        $this->assertRoles(['editor'], $first);
        $this->assertRoles([], $second);
    }

    /** @return array<string, array{string}> */
    public function for_settings(): array
    {
        return [
            self::ASSET_ACCESS => [self::ASSET_ACCESS],
            self::DELEGATION => [self::DELEGATION],
            self::BOTH => [self::BOTH],
        ];
    }

    /** @dataProvider for_checks */
    public function test_the_filter_gets_an_empty_list_and_the_checked_user_after_the_last_asset_page(
        string $check
    ): void {
        $this->assetPages = 3;
        $this->nameRoles(['editor'], 'author');
        $userId = $this->connectedUser(['editor', 'author']);
        $events = [];
        $checked = null;
        add_action('cardanopress_wallet_status_checks', static function (WP_User $user) use (&$checked): void {
            $checked = $user;
        });
        add_action('cardanopress_associated_assets', static function ($stake, $response, $page) use (&$events): void {
            $events[] = 'page ' . $page;
        }, 10, 3);
        $this->answerFilter(static function ($roles) use (&$events) {
            $events[] = 'filter';

            return ['editor', 'author'];
        });

        $this->check($userId, $check);

        // Once for each setting, and the second call does not start from the first one's answer.
        $this->assertSame(['page 1', 'page 2', 'page 3', 'filter', 'filter'], $events);
        $this->assertSame([[], []], array_column($this->asked, 0));
        $this->assertInstanceOf(WP_User::class, $checked);
        $this->assertSame($userId, $checked->ID);
        $this->assertSame($checked, $this->asked[0][1]);
        $this->assertSame($checked, $this->asked[1][1]);
        $this->assertRoles(['editor', 'author'], $userId);
    }

    /** @return array<string, array{string, string, string}> */
    public function for_nothing_to_take_back(): array
    {
        $cases = [];

        foreach (['not held', 'failed reads', 'take-backs turned off', 'the default role'] as $reason) {
            foreach ($this->for_settings_and_checks() as $name => $case) {
                $cases[$reason . ', ' . $name] = [$reason, ...$case];
            }
        }

        return $cases;
    }

    /** @dataProvider for_nothing_to_take_back */
    public function test_the_filter_is_not_applied_when_no_role_would_be_taken_back(
        string $reason,
        string $setting,
        string $check
    ): void {
        $roles = 'not held' === $reason ? [] : ['editor'];
        $this->nameEditorIn($setting);
        $userId = $this->connectedUser($roles);

        if ('failed reads' === $reason) {
            $this->readable = false;
        } elseif ('take-backs turned off' === $reason) {
            add_filter('cardanopress_manage_gated_roles', '__return_false');
        } elseif ('the default role' === $reason) {
            update_option('default_role', 'editor');
        }

        $this->answerFilter(static fn () => []);
        $this->check($userId, $check);

        $this->assertSame([], $this->asked);
        $this->assertRoles($roles, $userId);
        $this->assertSame([], $this->changes);
    }
}
