<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\CardanoPHP\Utilities\Bech32;
use CardanoPress\Dependencies\CBOR\CBOREncoder;
use CardanoPress\Dependencies\CBOR\Types\CBORByteString;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Monolog\Handler\NullHandler;
use CardanoPress\Dependencies\Monolog\Handler\TestHandler;
use CardanoPress\Dependencies\Monolog\Logger;
use PBWebDev\CardanoPress\Actions\CoreAction;
use PBWebDev\CardanoPress\Actions\Messager;
use PBWebDev\CardanoPress\Actions\WalletAction;
use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Blockfrost;
use PBWebDev\CardanoPress\Profile;
use ReflectionProperty;
use Tests\LoadDependencies;
use WP_Ajax_UnitTestCase;
use WP_User;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

class WalletSecurityTest extends WP_Ajax_UnitTestCase
{
    use LoadDependencies;

    /** @var array<string, mixed> */
    private array $options = [];
    private ?Profile $profile = null;
    private TestHandler $log;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        add_filter('allowed_http_origin', '__return_true');
        add_filter('send_auth_cookies', '__return_false');

        $this->options = [
            'asset_access' => [],
            'policy_ids' => [],
            'ua_additional_role' => '',
            'delegation_pool_id' => ['mainnet' => 'pool1abc', 'testnet' => 'pool1abc'],
            'ua_required_amount' => 0,
            'ua_required_epoch' => 1,
            'managed_roles' => [],
            'recaptcha_key' => [],
        ];
        $this->profile = null;
        $this->log = new TestHandler();
        $this->useApplication();
    }

    public function tear_down(): void
    {
        Blockfrost::useProjectIds('', '');
        unset($GLOBALS['wp_hasher']);

        parent::tear_down();
    }

    private function useApplication(): void
    {
        $test = $this;
        $application = $this->getMockBuilder(Application::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['option', 'logger', 'userProfile', 'isReady'])
            ->getMock();

        $application->method('option')->willReturnCallback(fn (string $key) => $test->options[$key] ?? '');
        $application->method('logger')->willReturn(new Logger('test', [$this->log]));
        $application->method('isReady')->willReturn(true);
        $application->method('userProfile')->willReturnCallback(fn () => $test->profile);

        (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $application);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<mixed>
     */
    private function call(object $target, string $method, array $post = []): array
    {
        $_POST = $post;
        $_REQUEST = $post;
        $this->_last_response = '';
        $level = ob_get_level();

        ob_start();

        try {
            $target->$method();
        } catch (WPAjaxDieContinueException | WPAjaxDieStopException $error) {
            // wp_send_json_* ended the request.
        }

        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        /** @var string $response Filled by the AJAX die handler during the call. */
        $response = $this->_last_response;
        $decoded = json_decode($response, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function wallet(): WalletAction
    {
        return new WalletAction();
    }

    private function signIn(int $userId): Profile
    {
        wp_set_current_user($userId);
        $this->profile = new Profile(wp_get_current_user());
        $_REQUEST['_ajax_nonce'] = wp_create_nonce(WalletAction::getNonce());

        return $this->profile;
    }

    /** @param array<string, mixed> $args */
    private function createUser(array $args = []): int
    {
        $userId = self::factory()->user->create($args);

        return $userId;
    }

    private function userData(int $userId): WP_User
    {
        $user = get_userdata($userId);
        assert($user instanceof WP_User);

        return $user;
    }

    /** @return array{string, string} Nonce and message from a fresh challenge. */
    private function challenge(): array
    {
        $response = $this->call($this->wallet(), 'getLoginChallenge');

        return [$response['data']['nonce'], $response['data']['message']];
    }

    private function bech32(string $prefix, string $bytes): string
    {
        $values = unpack('C*', $bytes);
        assert(is_array($values));

        return Bech32::encode($prefix, Bech32::toWords(array_values($values)), 1000);
    }

    /** @return array{stake: string, wallet: string, secret: string, hash: string} */
    private function account(): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $hash = sodium_crypto_generichash(sodium_crypto_sign_publickey($keypair), '', 28);

        return [
            'stake' => $this->bech32('stake', "\xE1" . $hash),
            'wallet' => $this->bech32('addr', "\x01" . random_bytes(28) . $hash),
            'secret' => sodium_crypto_sign_secretkey($keypair),
            'hash' => $hash,
        ];
    }

    /**
     * @param array{stake: string, wallet: string, secret: string, hash: string} $account
     * @return array<string, string>
     */
    private function loginPost(array $account, string $token, ?string $message = null): array
    {
        $message ??= CoreAction::challengeMessage($token);
        $publicKey = sodium_crypto_sign_publickey_from_secretkey($account['secret']);
        $address = new CBORByteString("\xE1" . $account['hash']);
        $protected = new CBORByteString(CBOREncoder::encode([1 => -8, 'address' => $address]));
        $payload = new CBORByteString($message);
        $structure = (string) CBOREncoder::encode(['Signature1', $protected, new CBORByteString(''), $payload]);
        $signature = new CBORByteString(sodium_crypto_sign_detached($structure, $account['secret']));
        $sign1 = bin2hex((string) CBOREncoder::encode([$protected, ['hashed' => false], $payload, $signature]));
        $key = bin2hex((string) CBOREncoder::encode([1 => 1, 3 => -8, -1 => 6, -2 => new CBORByteString($publicKey)]));

        return [
            'query_network' => 'mainnet',
            'wallet_address' => $account['wallet'],
            'stake_address' => $account['stake'],
            'data_signature' => (string) json_encode(['signature' => $sign1, 'key' => $key]),
            'login_nonce' => $token,
        ];
    }

    public function test_filter_dropping_the_token_still_yields_the_token(): void
    {
        $seen = [];

        add_filter('cardanopress_data_message', function ($message, $token = '') use (&$seen) {
            $seen[] = $token;

            return 'Fixed text';
        }, 10, 2);

        $message = CoreAction::challengeMessage('abc123');

        $this->assertSame(['abc123'], $seen);
        $this->assertStringContainsString('abc123', $message);
        $this->assertStringStartsWith('Fixed text', $message);
    }

    public function test_default_message_names_the_site_host_on_one_line(): void
    {
        $message = CoreAction::challengeMessage('abc123');
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);

        $this->assertStringContainsString('(' . $host . ')', $message);
        $this->assertStringEndsWith('One-time nonce: abc123', $message);
        $this->assertStringNotContainsString("\n", $message);
    }

    public function test_challenge_token_is_stateless_and_verifiable(): void
    {
        global $wpdb;

        $count = "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%cardanopress_login%'";
        $before = (int) $wpdb->get_var($count);
        [$token, $message] = $this->challenge();
        $after = (int) $wpdb->get_var($count);

        $this->assertSame($before, $after);
        $this->assertSame(CoreAction::challengeMessage($token), $message);
        $this->assertTrue(WalletAction::isFreshChallenge($token));
    }

    public function test_tampered_expired_and_foreign_tokens_are_rejected(): void
    {
        [$token] = $this->challenge();
        $middle = intdiv(strlen($token), 2);
        $tampered = substr_replace($token, 'A' === $token[$middle] ? 'B' : 'A', $middle, 1);

        $this->assertFalse(WalletAction::isFreshChallenge($tampered));
        $this->assertFalse(WalletAction::isFreshChallenge($token . 'A'));
        $this->assertFalse(WalletAction::isFreshChallenge(''));
        $this->assertFalse(WalletAction::isFreshChallenge(bin2hex(random_bytes(16))));
        $expired = WalletAction::makeChallengeToken(time() - WalletAction::CHALLENGE_TTL - 5);

        $this->assertFalse(WalletAction::isFreshChallenge($expired));
        $this->assertFalse(WalletAction::isFreshChallenge(WalletAction::makeChallengeToken(time() + 3600)));
        $this->assertTrue(WalletAction::isFreshChallenge(WalletAction::makeChallengeToken(time() - 30)));

        $account = $this->account();
        $response = $this->call($this->wallet(), 'initializeUserAccount', $this->loginPost($account, $tampered));

        $this->assertFalse($response['success']);
        $this->assertSame(Messager::getAjaxMessage('incorrectSignature'), $response['data']);
        $this->assertFalse(username_exists(md5($account['stake'])));
    }

    public function test_token_is_only_burned_after_the_signature_verifies_and_then_cannot_be_reused(): void
    {
        $account = $this->account();
        $other = $this->account();
        [$token] = $this->challenge();

        // A bad signature must not burn the token.
        $bad = $this->loginPost($other, $token);
        $bad['stake_address'] = $account['stake'];
        $this->assertFalse($this->call($this->wallet(), 'initializeUserAccount', $bad)['success']);

        $good = $this->loginPost($account, $token);
        $first = $this->call($this->wallet(), 'initializeUserAccount', $good);

        $this->assertTrue($first['success']);
        $userId = username_exists(md5($account['stake']));
        $this->assertNotFalse($userId);
        $this->assertSame($account['stake'], get_user_meta($userId, WalletAction::LOGIN_MARKER, true));

        wp_set_current_user(0);
        $replay = $this->call($this->wallet(), 'initializeUserAccount', $good);

        $this->assertFalse($replay['success']);
        $this->assertSame(Messager::getAjaxMessage('incorrectSignature'), $replay['data']);
        $this->assertSame(0, get_current_user_id());
    }

    public function test_preregistered_user_with_an_email_and_no_marker_is_refused(): void
    {
        $account = $this->account();
        $userId = $this->createUser([
            'user_login' => md5($account['stake']),
            'user_email' => 'squatter@example.org',
        ]);
        [$token] = $this->challenge();

        $response = $this->call($this->wallet(), 'initializeUserAccount', $this->loginPost($account, $token));

        $this->assertFalse($response['success']);
        $this->assertSame(Messager::getAjaxMessage('accountNotLinked'), $response['data']);
        $this->assertSame(0, get_current_user_id());
        $this->assertSame('', (string) get_user_meta($userId, WalletAction::LOGIN_MARKER, true));
    }

    public function test_legacy_user_without_an_email_is_accepted_and_marked(): void
    {
        global $wpdb;

        $account = $this->account();
        $userId = $this->createUser(['user_login' => md5($account['stake'])]);
        $wpdb->update($wpdb->users, ['user_email' => ''], ['ID' => $userId]);
        clean_user_cache($userId);
        [$token] = $this->challenge();

        $response = $this->call($this->wallet(), 'initializeUserAccount', $this->loginPost($account, $token));

        $this->assertTrue($response['success']);
        $this->assertSame($userId, get_current_user_id());
        $this->assertSame($account['stake'], get_user_meta($userId, WalletAction::LOGIN_MARKER, true));
    }

    public function test_legacy_user_connected_to_the_stake_is_accepted_and_marked(): void
    {
        $account = $this->account();
        $userId = $this->createUser([
            'user_login' => md5($account['stake']),
            'user_email' => 'legacy@example.org',
        ]);
        update_user_meta($userId, 'cardanopress_connected_stake', $account['stake']);
        [$token] = $this->challenge();

        $response = $this->call($this->wallet(), 'initializeUserAccount', $this->loginPost($account, $token));

        $this->assertTrue($response['success']);
        $this->assertSame($account['stake'], get_user_meta($userId, WalletAction::LOGIN_MARKER, true));
    }

    public function test_new_wallet_login_is_refused_when_the_password_cannot_be_hashed(): void
    {
        // wp_hash_password() hands back whatever a plugin's own $wp_hasher returns.
        $GLOBALS['wp_hasher'] = new class {
            /** @return null */
            public function HashPassword(string $password)
            {
                return null;
            }
        };
        $account = $this->account();
        [$token] = $this->challenge();

        $response = $this->call($this->wallet(), 'initializeUserAccount', $this->loginPost($account, $token));

        $this->assertFalse($response['success']);
        $this->assertSame(Messager::getAjaxMessage('somethingWrong'), $response['data']);
        $this->assertFalse(username_exists(md5($account['stake'])));
        $this->assertSame(0, get_current_user_id());
        $this->assertTrue($this->log->hasErrorThatContains('Could not hash the password'));
    }

    /** @return array<string, array{string}> */
    public function for_simple_value_signature(): array
    {
        return [
            'simple value 0' => ['e0'],
            'half float' => ['f9'],
            'array holding simple value 0' => ['84e0'],
        ];
    }

    /**
     * @dataProvider for_simple_value_signature
     */
    public function test_signature_with_a_simple_value_is_refused_without_a_php_error(string $lead): void
    {
        [$token, $message] = $this->challenge();
        $post = $this->loginPost($this->account(), $token);
        $post['data_signature'] = (string) json_encode([
            'signature' => $lead . bin2hex($message) . str_repeat('00', 66),
            'key' => str_repeat('a4', 42),
        ]);
        $errors = [];

        // StakeProof::verify() catches Throwable, so an error converted by PHPUnit would go unseen.
        set_error_handler(static function (int $level, string $error, string $file, int $line) use (&$errors): bool {
            $errors[] = sprintf('%s at %s:%d', $error, basename($file), $line);

            return true;
        }, E_DEPRECATED | E_WARNING);

        try {
            $response = $this->call($this->wallet(), 'initializeUserAccount', $post);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($response['success']);
        $this->assertSame(Messager::getAjaxMessage('incorrectSignature'), $response['data']);
        $this->assertSame([], $errors);
    }

    /** @param array<int, array{int, array<mixed>|null}> $responses */
    private function blockfrost(array $responses): Blockfrost
    {
        $queue = array_map([$this, 'response'], $responses);
        $blockfrost = new Blockfrost('mainnet', new Logger('test', [new NullHandler()]));
        $blockfrost->setClient(new BlockfrostClient('tester', HandlerStack::create(new MockHandler($queue))));

        return $blockfrost;
    }

    /** @param array{int, array<mixed>|null} $item */
    private function response(array $item): Response
    {
        return new Response($item[0], [], (string) json_encode($item[1]));
    }

    private function connectedUser(string $network, string ...$roles): Profile
    {
        $userId = $this->createUser(['role' => 'subscriber']);
        $user = $this->userData($userId);

        foreach ($roles as $role) {
            $user->add_role($role);
        }

        update_user_meta($userId, 'cardanopress_connected_network', $network);
        update_user_meta($userId, 'cardanopress_connected_wallet', 'addr1test');
        update_user_meta($userId, 'cardanopress_connected_stake', 'stake1test');

        return new Profile($this->userData($userId));
    }

    /** @return string[] */
    private function roles(Profile $profile): array
    {
        return $this->userData($profile->getData('ID'))->roles;
    }

    /** @return array<string, array{array<string, mixed>|null, int}> */
    public function for_asset_metadata(): array
    {
        $metadata = [
            'name' => 'Test',
            'description' => '',
            'ticker' => 'TST',
            'url' => '',
            'logo' => '',
            'decimals' => 0,
        ];

        return [
            'registry metadata' => [$metadata, 12 * 3600],
            'no registry metadata' => [null, 3600],
        ];
    }

    /**
     * Registry metadata missing now can still arrive, so that answer is kept only an hour.
     *
     * @dataProvider for_asset_metadata
     * @param array<string, mixed>|null $metadata
     */
    public function test_asset_details_are_cached_shorter_without_registry_metadata(?array $metadata, int $ttl): void
    {
        $policyId = str_repeat('a', 56);
        $unit = $policyId . '74657374';
        $this->options['asset_access'] = [['id' => $policyId, 'role' => 'editor']];
        $profile = $this->connectedUser('mainnet');
        $asset = [
            'asset' => $unit,
            'policy_id' => $policyId,
            'asset_name' => '74657374',
            'fingerprint' => 'asset1test',
            'quantity' => '1',
            'onchain_metadata' => null,
            'metadata' => $metadata,
        ];
        $blockfrost = $this->blockfrost([[200, [['unit' => $unit, 'quantity' => '1']]], [200, $asset]]);

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $blockfrost);

        $key = CoreAction::ASSET_CACHE_PREFIX . md5('mainnet|' . $unit);
        $this->assertSame($asset, get_transient($key));
        $this->assertEqualsWithDelta(time() + $ttl, (int) get_option('_transient_timeout_' . $key), 5);
    }

    /** A site that moves its testnet side to another Network reads that Network's assets at once. */
    public function test_asset_details_are_cached_per_network(): void
    {
        $policyId = str_repeat('a', 56);
        $unit = $policyId . '74657374';
        $this->options['asset_access'] = [['id' => $policyId, 'role' => 'editor']];
        $profile = $this->connectedUser('testnet');
        $holding = [200, [['unit' => $unit, 'quantity' => '1']]];
        $asset = static fn (string $name) => [
            'asset' => $unit,
            'policy_id' => $policyId,
            'asset_name' => '74657374',
            'fingerprint' => 'asset1' . $name,
            'quantity' => '1',
            'onchain_metadata' => null,
            'metadata' => null,
        ];
        $settings = [
            'chain_provider' => 'demeter',
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['mainnet' => '', 'preprod' => 'preprodKey', 'preview' => 'previewKey'],
        ];

        update_option(Admin::OPTION_KEY, $settings);
        $preprod = $this->blockfrost([$holding, [200, $asset('preprod')]]);
        (new CoreAction())->checkWalletAssets('stake_test1', $profile, $preprod);

        update_option(Admin::OPTION_KEY, ['chain_testnet' => 'preview'] + $settings);
        $queue = new MockHandler([$this->response($holding), $this->response([200, $asset('preview')])]);
        $blockfrost = new Blockfrost('testnet', new Logger('test', [new NullHandler()]));
        $blockfrost->setClient(new BlockfrostClient('tester', HandlerStack::create($queue)));
        (new CoreAction())->checkWalletAssets('stake_test1', $profile, $blockfrost);

        $this->assertSame(0, $queue->count(), 'The preview asset was not requested.');
        $this->assertSame($asset('preview'), get_transient(CoreAction::ASSET_CACHE_PREFIX . md5('preview|' . $unit)));
        $this->assertSame($asset('preprod'), get_transient(CoreAction::ASSET_CACHE_PREFIX . md5('preprod|' . $unit)));
    }

    /** A wallet network that reads no Network has nothing to share a cache entry with. */
    public function test_asset_details_are_not_cached_without_a_network(): void
    {
        $policyId = str_repeat('a', 56);
        $unit = $policyId . '74657374';
        $this->options['asset_access'] = [['id' => $policyId, 'role' => 'editor']];
        $profile = $this->connectedUser('preview');
        $asset = ['asset' => $unit, 'policy_id' => $policyId, 'asset_name' => '74657374', 'metadata' => null];

        update_option(Admin::OPTION_KEY, ['chain_provider' => 'demeter', 'chain_testnet' => 'preprod']);
        (new CoreAction())->checkWalletAssets(
            'stake_test1',
            $profile,
            $this->blockfrost([[200, [['unit' => $unit, 'quantity' => '1']]], [200, $asset]])
        );

        foreach (['', 'preview', 'preprod', 'testnet'] as $network) {
            $this->assertFalse(get_transient(CoreAction::ASSET_CACHE_PREFIX . md5($network . '|' . $unit)));
        }
    }

    public function test_asset_roles_are_kept_when_a_blockfrost_call_fails(): void
    {
        $this->options['asset_access'] = [['id' => str_repeat('a', 56), 'role' => 'editor']];
        $profile = $this->connectedUser('mainnet', 'editor');

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $this->blockfrost([[500, ['error' => 'x']]]));

        $this->assertContains('editor', $this->roles($profile));
    }

    public function test_asset_roles_are_removed_after_a_complete_fetch(): void
    {
        $this->options['asset_access'] = [['id' => str_repeat('a', 56), 'role' => 'editor']];
        $profile = $this->connectedUser('mainnet', 'editor');

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $this->blockfrost([[200, []]]));

        $roles = $this->roles($profile);
        $this->assertNotContains('editor', $roles);
        $this->assertContains('subscriber', $roles);
    }

    public function test_default_role_is_never_removed(): void
    {
        $this->options['asset_access'] = [['id' => str_repeat('a', 56), 'role' => 'subscriber']];
        $profile = $this->connectedUser('mainnet');

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $this->blockfrost([[200, []]]));

        $this->assertContains('subscriber', $this->roles($profile));
    }

    public function test_opt_out_filter_keeps_roles(): void
    {
        add_filter('cardanopress_manage_gated_roles', '__return_false');
        $this->options['asset_access'] = [['id' => str_repeat('a', 56), 'role' => 'editor']];
        $profile = $this->connectedUser('mainnet', 'editor');

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $this->blockfrost([[200, []]]));

        $this->assertContains('editor', $this->roles($profile));
    }

    public function test_test_networks_remove_gated_roles_and_grant_none(): void
    {
        $this->options['asset_access'] = [
            ['id' => str_repeat('a', 56), 'role' => 'editor'],
            ['id' => str_repeat('b', 56), 'role' => 'subscriber'],
        ];
        $profile = $this->connectedUser('testnet', 'editor');
        $holding = [['unit' => str_repeat('a', 56) . '6e6674', 'quantity' => '1']];
        $details = ['policy_id' => str_repeat('a', 56), 'asset_name' => '6e6674', 'onchain_metadata' => []];

        (new CoreAction())->checkWalletAssets(
            'stake1test',
            $profile,
            $this->blockfrost([[200, $holding], [200, $details]])
        );

        $roles = $this->roles($profile);
        $this->assertNotContains('editor', $roles);
        $this->assertContains('subscriber', $roles);
    }

    public function test_test_networks_keep_roles_when_the_manage_filter_is_off(): void
    {
        add_filter('cardanopress_manage_gated_roles', '__return_false');
        $this->options['asset_access'] = [['id' => str_repeat('a', 56), 'role' => 'editor']];
        $profile = $this->connectedUser('testnet', 'editor');

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $this->blockfrost([[200, []]]));

        $this->assertContains('editor', $this->roles($profile));
    }

    public function test_test_network_delegation_role_is_removed(): void
    {
        $this->options['ua_additional_role'] = 'contributor';
        $profile = $this->connectedUser('testnet', 'contributor');
        $history = [['pool_id' => 'pool1abc', 'amount' => '5000000', 'active_epoch' => 500]];

        (new CoreAction())->checkDelegationStatus(
            'stake1test',
            'testnet',
            $profile,
            $this->blockfrost([[200, []], [200, $history], [200, ['epoch' => 400]]])
        );

        $this->assertNotContains('contributor', $this->roles($profile));
    }

    public function test_test_networks_follow_the_mainnet_rules_when_allowed(): void
    {
        add_filter('cardanopress_allow_testnet_roles', '__return_true');
        $this->options['asset_access'] = [['id' => str_repeat('a', 56), 'role' => 'editor']];
        $profile = $this->connectedUser('testnet', 'editor');

        (new CoreAction())->checkWalletAssets('stake1test', $profile, $this->blockfrost([[200, []]]));

        $this->assertNotContains('editor', $this->roles($profile));
    }

    /** @return array<string, array{string, bool}> */
    public function for_saved_test_network(): array
    {
        return [
            'matching the testnet network' => ['preprod', true],
            'not matching it' => ['preview', false],
        ];
    }

    /**
     * Wallets connected before 1.36.5 can have preprod or preview saved as their network.
     *
     * @dataProvider for_saved_test_network
     */
    public function test_a_saved_test_network_checks_the_testnet_pool(string $network, bool $delegated): void
    {
        add_filter('cardanopress_allow_testnet_roles', '__return_true');
        update_option('cardanopress', [
            'chain_testnet' => 'preprod',
            'demeter_api_key' => ['preprod' => 'blockfrostPreprodKey', 'preview' => 'blockfrostPreviewKey'],
        ]);
        $this->options['ua_additional_role'] = 'contributor';
        $this->options['delegation_pool_id'] = ['mainnet' => 'pool1main', 'testnet' => 'pool1test'];
        $profile = $this->connectedUser($network);
        $history = [['pool_id' => 'pool1test', 'amount' => '5000000', 'active_epoch' => 500]];

        (new CoreAction())->checkDelegationStatus(
            'stake1test',
            $network,
            $profile,
            $this->blockfrost([[200, []], [200, $history], [200, ['epoch' => 400]]])
        );

        $this->assertSame($delegated, in_array('contributor', $this->roles($profile), true));
    }

    public function test_recheck_moves_a_daily_schedule_to_hourly(): void
    {
        $core = new CoreAction();

        wp_clear_scheduled_hook(CoreAction::RECHECK_HOOK);
        wp_schedule_event(time() + 600, 'daily', CoreAction::RECHECK_HOOK);

        $core->scheduleRecheck();
        $this->assertSame('hourly', wp_get_schedule(CoreAction::RECHECK_HOOK));

        $next = wp_next_scheduled(CoreAction::RECHECK_HOOK);
        $core->scheduleRecheck();
        $this->assertSame($next, wp_next_scheduled(CoreAction::RECHECK_HOOK));

        wp_clear_scheduled_hook(CoreAction::RECHECK_HOOK);
        $core->scheduleRecheck();
        $this->assertSame('hourly', wp_get_schedule(CoreAction::RECHECK_HOOK));
    }

    public function test_padded_and_standard_base64_variants_of_a_token_are_refused(): void
    {
        $raw = '';

        // Find a token whose text uses - or _, so the standard alphabet differs
        do {
            $token = WalletAction::makeChallengeToken();
        } while (false === strpbrk($token, '-_'));

        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        assert(is_string($raw));

        $this->assertTrue(WalletAction::isFreshChallenge($token));
        $this->assertFalse(WalletAction::isFreshChallenge(strtr($token, '-_', '+/')));
        $this->assertFalse(WalletAction::isFreshChallenge($token . '='));
        $this->assertFalse(WalletAction::isFreshChallenge(base64_encode($raw)));
        $this->assertFalse(WalletAction::isFreshChallenge(' ' . $token));
    }

    public function test_delegation_role_follows_a_complete_check_only(): void
    {
        $this->options['ua_additional_role'] = 'contributor';
        $core = new CoreAction();

        $failed = $this->connectedUser('mainnet', 'contributor');
        $core->checkDelegationStatus('stake1test', 'mainnet', $failed, $this->blockfrost([[200, []], [500, []]]));
        $this->assertContains('contributor', $this->roles($failed));

        $lapsed = $this->connectedUser('mainnet', 'contributor');
        $core->checkDelegationStatus('stake1test', 'mainnet', $lapsed, $this->blockfrost([[200, []], [200, []]]));
        $this->assertNotContains('contributor', $this->roles($lapsed));

        $active = $this->connectedUser('mainnet');
        $history = [['pool_id' => 'pool1abc', 'amount' => '5000000', 'active_epoch' => 500]];
        $core->checkDelegationStatus(
            'stake1test',
            'mainnet',
            $active,
            $this->blockfrost([[200, []], [200, $history], [200, ['epoch' => 400]]])
        );
        $this->assertContains('contributor', $this->roles($active));
    }

    public function test_sync_is_throttled_per_user(): void
    {
        $this->signIn($this->createUser());

        $first = $this->call($this->wallet(), 'syncUserAssets', ['_ajax_nonce' => $_REQUEST['_ajax_nonce']]);
        $second = $this->call($this->wallet(), 'syncUserAssets', ['_ajax_nonce' => $_REQUEST['_ajax_nonce']]);

        $this->assertTrue($first['success']);
        $this->assertFalse($second['success']);
        $this->assertSame(Messager::getAjaxMessage('throttled'), $second['data']);
    }

    public function test_account_details_refuse_an_address_that_is_not_the_users_own(): void
    {
        Blockfrost::useProjectIds('mainnet_test', 'testnet_test');
        $userId = $this->createUser();
        $own = 'stake1' . str_repeat('p', 50);

        // No connected stake: the posted address must not be used as a fallback.
        $this->signIn($userId);
        $post = ['_ajax_nonce' => $_REQUEST['_ajax_nonce'], 'query_network' => 'mainnet'];
        $other = 'stake1' . str_repeat('q', 50);

        $response = $this->call($this->wallet(), 'getAccountDetails', $post + ['reward_address' => $other]);

        $this->assertFalse($response['success']);
        $this->assertSame(Messager::getAjaxMessage('notPermitted'), $response['data']);

        // Connected, but a different address is posted: refused, never substituted.
        update_user_meta($userId, 'cardanopress_connected_stake', $own);
        $this->signIn($userId);

        // Repeated calls are refused for the address, not throttled.
        foreach ([1, 2] as $ignored) {
            $response = $this->call($this->wallet(), 'getAccountDetails', $post + ['reward_address' => $other]);

            $this->assertFalse($response['success']);
            $this->assertSame(Messager::getAjaxMessage('notPermitted'), $response['data']);
        }

        // Omitting reward_address is an invalid request.
        $response = $this->call($this->wallet(), 'getAccountDetails', $post);

        $this->assertFalse($response['success']);
        $this->assertNotSame(Messager::getAjaxMessage('blockfrostError'), $response['data']);
    }

    public function test_handle_must_be_one_the_user_holds(): void
    {
        $profile = $this->signIn($this->createUser());
        $profile->saveHandles(['$alice']);
        $nonce = $_REQUEST['_ajax_nonce'];

        $refused = $this->call($this->wallet(), 'saveUserHandle', ['_ajax_nonce' => $nonce, 'ada_handle' => '$bob']);
        $this->assertFalse($refused['success']);
        $this->assertSame('', $profile->getFavoriteHandle());

        $accepted = $this->call($this->wallet(), 'saveUserHandle', ['_ajax_nonce' => $nonce, 'ada_handle' => '$alice']);
        $this->assertTrue($accepted['success']);
        $this->assertSame('$alice', $profile->getFavoriteHandle());
    }
}
