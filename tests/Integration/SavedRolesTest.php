<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\Psr\Log\NullLogger;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PBWebDev\CardanoPress\Admin;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class SavedRolesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const OFFERED = [
        'editor' => 'Editor',
        'author' => 'Author',
        'contributor' => 'Contributor',
        'subscriber' => 'Subscriber',
    ];

    private const DELEGATION = '[ua_additional_role]';
    private const ASSET = '[asset_access][0][role]';
    private const NEW_ASSET = '[asset_access][i-x][role]';
    private const MANAGED = '[managed_roles][]';

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }
    }

    /**
     * Starts a new request with these saved settings. The settings boxes are built on init, which the suite has
     * already run, so it runs again with only the plugin's settings on it. Saving is not sanitized here, so a
     * damaged value is stored as it is.
     *
     * @param array<string, mixed> $saved
     */
    private function admin(array $saved): Admin
    {
        remove_all_filters('sanitize_option_' . Admin::OPTION_KEY);
        update_option(Admin::OPTION_KEY, $saved);

        foreach (['normal', 'side'] as $context) {
            remove_all_actions('themeplate_settings_' . Admin::OPTION_KEY . '_' . $context);
        }

        $admin = new Admin(new NullLogger());

        remove_all_actions('init');
        $admin->setupHooks();
        do_action('init');

        return $admin;
    }

    /** @param array<string, mixed> $saved */
    private function form(array $saved): DOMXPath
    {
        $this->admin($saved);

        ob_start();

        foreach (['normal', 'side'] as $context) {
            do_action('themeplate_settings_' . Admin::OPTION_KEY . '_' . $context, Admin::OPTION_KEY);
        }

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    /** @return array<string, string> label by value, in the order shown */
    private function roles(DOMXPath $form, string $field, string $predicate = ''): array
    {
        $select = sprintf("//select[@name='%s%s']", Admin::OPTION_KEY, $field);
        $options = $form->query($select . '/option' . $predicate);
        $roles = [];

        $this->assertSame(1.0, $form->evaluate("count($select)"));
        $this->assertInstanceOf(DOMNodeList::class, $options);

        foreach ($options as $option) {
            $this->assertInstanceOf(DOMElement::class, $option);
            $this->assertArrayNotHasKey($option->getAttribute('value'), $roles);

            $roles[$option->getAttribute('value')] = $option->textContent;
        }

        return $roles;
    }

    /** @return array<string, string> */
    private function selected(DOMXPath $form, string $field): array
    {
        return $this->roles($form, $field, '[@selected]');
    }

    /** @return array<string, mixed> */
    private static function naming(string $field, string $role): array
    {
        return [
            self::DELEGATION => ['ua_additional_role' => $role],
            self::ASSET => ['asset_access' => [['name' => 'Pass', 'id' => 'aa41', 'role' => $role]]],
            self::MANAGED => ['managed_roles' => [$role]],
        ][$field];
    }

    /** Takes a role out of the list the way a site does; the list has neither Administrator nor a removed role. */
    private function takeOut(string $role): void
    {
        add_filter('cardanopress_selectable_roles', static fn (array $roles) => array_diff_key($roles, [$role => '']));
    }

    /** @return array<string, array{string, string, string}> */
    public function for_missing_role(): array
    {
        $sets = [];

        foreach (
            [
                'delegation user access' => self::DELEGATION,
                'asset access' => self::ASSET,
                'managed roles' => self::MANAGED,
            ] as $name => $field
        ) {
            $sets[$name . ', removed'] = [$field, 'vip', 'vip (no longer registered)'];
            $sets[$name . ', administrator'] = [$field, 'administrator', 'Administrator (no longer offered)'];
            $sets[$name . ', taken out with the filter'] = [$field, 'editor', 'Editor (no longer offered)'];
        }

        return $sets;
    }

    /** @dataProvider for_missing_role */
    public function test_a_missing_role_stays_the_marked_choice(string $field, string $role, string $label): void
    {
        $this->takeOut($role);

        $form = $this->form(self::naming($field, $role));

        $this->assertSame([$role => $label], $this->selected($form, $field));
        $this->assertCount(1, array_keys($this->roles($form, $field), $label, true));
    }

    /** @dataProvider for_missing_role */
    public function test_a_missing_role_is_listed_only_where_the_setting_names_it(string $field, string $role): void
    {
        $this->takeOut($role);

        $form = $this->form(self::naming($field, $role));
        $offered = array_diff_key(self::OFFERED, [$role => '']);

        $this->assertArrayHasKey($role, $this->roles($form, $field));

        foreach (array_diff([self::DELEGATION, self::ASSET, self::MANAGED], [$field]) as $other) {
            $this->assertSame($offered, array_diff_key($this->roles($form, $other), ['' => '']));
        }

        $form = $this->form(self::naming($field, 'author'));

        $this->assertSame(['author' => 'Author'], $this->selected($form, $field));
        $this->assertSame($offered, $this->roles($form, $field));
    }

    public function test_missing_managed_roles_stay_selected_and_come_first(): void
    {
        $form = $this->form(['managed_roles' => ['author', 'vip', 'administrator']]);
        $missing = [
            'vip' => 'vip (no longer registered)',
            'administrator' => 'Administrator (no longer offered)',
        ];

        $this->assertSame($missing + ['author' => 'Author'], $this->selected($form, self::MANAGED));
        $this->assertSame($missing + self::OFFERED, $this->roles($form, self::MANAGED));
    }

    public function test_asset_access_rules_share_the_missing_roles_they_name(): void
    {
        $form = $this->form(['asset_access' => [
            ['name' => 'Pass', 'id' => 'aa41', 'role' => 'vip'],
            ['name' => 'Badge', 'id' => 'bb41', 'role' => 'author'],
        ]]);

        $this->assertSame(['author' => 'Author'], $this->selected($form, '[asset_access][1][role]'));
        $this->assertArrayHasKey('vip', $this->roles($form, '[asset_access][1][role]'));
        $this->assertArrayHasKey('vip', $this->roles($form, self::NEW_ASSET));
        $this->assertSame([''], array_keys($this->selected($form, self::NEW_ASSET)));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_setting_without_a_role(): array
    {
        return [
            'nothing saved' => [[]],
            'saved empty' => [[
                'ua_additional_role' => '',
                'asset_access' => [['name' => 'Pass', 'id' => 'aa41', 'role' => '']],
                'managed_roles' => [],
            ]],
            'saved without the role' => [['asset_access' => [['name' => 'Pass', 'id' => 'aa41']]]],
        ];
    }

    /**
     * @dataProvider for_setting_without_a_role
     * @param array<string, mixed> $saved
     */
    public function test_a_setting_without_a_role_starts_on_the_empty_choice(array $saved): void
    {
        $form = $this->form($saved);

        foreach ([self::DELEGATION, self::ASSET, self::NEW_ASSET] as $field) {
            $selected = $this->selected($form, $field);

            $this->assertSame([''], array_keys($selected));
            $this->assertStringContainsString('Select', $selected['']);
            $this->assertSame(self::OFFERED, array_diff_key($this->roles($form, $field), $selected));
        }

        $this->assertSame([], $this->selected($form, self::MANAGED));
        $this->assertSame(self::OFFERED, $this->roles($form, self::MANAGED));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_damaged_value(): array
    {
        return [
            'delegation user access, list' => [['ua_additional_role' => ['vip']]],
            'delegation user access, number' => [['ua_additional_role' => 7]],
            'delegation user access, true' => [['ua_additional_role' => true]],
            'delegation user access, nested list' => [['ua_additional_role' => [['vip']]]],
            'asset access, string' => [['asset_access' => 'vip']],
            'asset access, list of strings' => [['asset_access' => ['vip']]],
            'asset access, single rule' => [['asset_access' => ['name' => 'Pass', 'id' => 'aa41', 'role' => 'vip']]],
            'asset access, role list' => [['asset_access' => [['name' => 'Pass', 'id' => 'aa41', 'role' => ['vip']]]]],
            'asset access, role number' => [['asset_access' => [['name' => 'Pass', 'id' => 'aa41', 'role' => 7]]]],
            'managed roles, string' => [['managed_roles' => 'vip']],
            'managed roles, number' => [['managed_roles' => 7]],
            'managed roles, keyed list' => [['managed_roles' => ['a' => 'vip', 'b' => 7]]],
            'managed roles, nested list' => [['managed_roles' => [['vip']]]],
        ];
    }

    /**
     * @dataProvider for_damaged_value
     * @param array<string, mixed> $saved
     */
    public function test_a_damaged_value_does_not_stop_the_page(array $saved): void
    {
        $form = $this->form($saved);

        foreach ([self::DELEGATION, self::NEW_ASSET, self::MANAGED] as $field) {
            $this->assertArrayHasKey('subscriber', $this->roles($form, $field));
        }
    }

    public function test_later_reads_in_the_request_see_settings_changed_after_init(): void
    {
        $admin = $this->admin([
            'ua_additional_role' => 'vip',
            'asset_access' => [['name' => 'Pass', 'id' => 'aa41', 'role' => 'vip']],
            'managed_roles' => ['vip'],
        ]);
        $changed = [
            'ua_additional_role' => 'author',
            'asset_access' => [['name' => 'Badge', 'id' => 'bb41', 'role' => 'author']],
            'managed_roles' => ['author'],
        ];

        update_option(Admin::OPTION_KEY, $changed);

        foreach ($changed as $key => $value) {
            $this->assertSame($value, $admin->getOption($key));
        }
    }

    public function test_the_role_filter_runs_once_without_the_saved_missing_roles(): void
    {
        $inputs = [];

        add_filter('cardanopress_selectable_roles', static function (array $roles) use (&$inputs) {
            $inputs[] = [$roles, did_action('init')];

            return $roles;
        });

        $before = did_action('init');

        $this->form(['ua_additional_role' => 'vip', 'managed_roles' => ['administrator']]);

        $this->assertSame([[self::OFFERED, $before + 1]], $inputs);
    }
}
