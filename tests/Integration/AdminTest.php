<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Admin;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\ChainSettings;
use PBWebDev\CardanoPress\Collection;
use ReflectionMethod;
use ReflectionProperty;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class AdminTest extends WP_UnitTestCase
{
    use LoadDependencies;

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
    }

    public function tear_down(): void
    {
        if (null !== $this->previous) {
            (new ReflectionProperty(Application::class, 'instance'))->setValue(null, $this->previous);
        }

        parent::tear_down();
    }

    /**
     * Stores the option first, since it is read once, then registers the settings
     * boxes the way the plugin does on init, which the suite has already run.
     *
     * @param array<string, mixed> $stored
     */
    private function application(array $stored): Application
    {
        update_option(Admin::OPTION_KEY, $stored);

        $application = new Application(CARDANOPRESS_FILE);
        $admin = (new ReflectionProperty(Application::class, 'admin'))->getValue($application);

        foreach (
            [
                'chainProviderFields',
                'demeterFields',
                'blockfrostFields',
                'googleRecaptchaFields',
                'poolDelegationFields',
                'paymentAddressFields',
                'assetsPolicyFields',
                'memberPagesFields',
                'userAccessFields',
                'assetAccessFields',
                'managedRoleFields',
            ] as $method
        ) {
            (new ReflectionMethod(Admin::class, $method))->invoke($admin);
        }

        return $application;
    }

    /** @return array<string, array{string, mixed}> */
    public function for_unsaved_default(): array
    {
        $networks = ['mainnet' => '', 'testnet' => ''];

        return [
            'chain provider' => ['chain_provider', ''],
            'testnet network' => ['chain_testnet', ''],
            'demeter keys' => ['demeter_api_key', ['mainnet' => '', 'preprod' => '', 'preview' => '']],
            'recaptcha keys' => ['recaptcha_key', ['site' => '', 'secret' => '']],
            'delegation pool' => ['delegation_pool_id', $networks],
            'payment amount' => ['payment_amount', '1'],
            'payment address' => ['payment_address', $networks],
            'payment split' => ['payment_split', '340'],
            'policy ids' => ['policy_ids', [['label' => '', 'value' => '']]],
            'required epoch' => ['ua_required_epoch', '1'],
            'required amount' => ['ua_required_amount', '1'],
            'asset access' => ['asset_access', [['name' => '', 'id' => '', 'role' => '']]],
            'managed roles' => ['managed_roles', []],
        ];
    }

    /**
     * @dataProvider for_unsaved_default
     * @param mixed $expected
     */
    public function test_unsaved_setting_reads_its_default(string $key, $expected): void
    {
        $application = $this->application([
            'blockfrost_project_id' => ['mainnet' => 'mainnetProjectId', 'testnet' => ''],
        ]);

        $this->assertSame($expected, $application->option($key));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_unset_chain_settings(): array
    {
        return [
            'posted empty' => [['chain_provider' => '', 'chain_testnet' => '']],
            'not posted' => [[]],
        ];
    }

    /**
     * An upgraded site keeps Blockfrost through any later save while its Chain Provider stays unset.
     *
     * @dataProvider for_unset_chain_settings
     * @param array<string, mixed> $posted
     */
    public function test_saving_unset_chain_settings_keeps_them_unset(array $posted): void
    {
        $projectIds = ['mainnet' => 'mainnetProjectId', 'testnet' => 'preprodProjectId'];
        $application = $this->application(['blockfrost_project_id' => $projectIds]);

        update_option(Admin::OPTION_KEY, $posted + ['blockfrost_project_id' => $projectIds]);

        $saved = get_option(Admin::OPTION_KEY);
        $settings = ChainSettings::current();

        $this->assertSame('', $saved['chain_provider'] ?? '');
        $this->assertSame('', $saved['chain_testnet'] ?? '');
        $this->assertSame('', $application->option('chain_provider'));
        $this->assertSame('blockfrost', $settings->provider());
        $this->assertSame('preprod', $settings->network('testnet'));
    }

    public function test_wanted_policy_ids_without_saved_policy_ids(): void
    {
        $this->application([
            'blockfrost_project_id' => ['mainnet' => 'mainnetProjectId', 'testnet' => ''],
        ]);

        $this->assertSame(
            [
                'f0ff48bbb7bbe9d59a40f1ce90e9e9d0ff5002ec48f232b49ca0fb9a',
                'c21f8b778503fbcee295d6e633c125f70bcc16c897d8873163c6577e',
            ],
            Collection::wantedPolicyIds()
        );
    }
}
