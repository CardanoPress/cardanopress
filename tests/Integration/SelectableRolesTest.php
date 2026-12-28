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

class SelectableRolesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const FIELDS = [
        'delegation user access' => '[ua_additional_role]',
        'asset access' => '[asset_access][0][role]',
        'managed roles' => '[managed_roles][]',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }
    }

    /** The suite does not undo a role that a test registers. */
    public function tearDown(): void
    {
        remove_role('vip');
        parent::tearDown();
    }

    /**
     * Starts a new request in which a theme or a later plugin runs its code once the plugin has loaded, then lists
     * the roles each setting offers. The settings boxes are built on init, which the suite has already run, so it
     * runs again with only the plugin's settings on it.
     *
     * @return array<string, array<string, string>> label by role, by setting
     */
    private function offeredAfter(callable $laterCode): array
    {
        delete_option(Admin::OPTION_KEY);

        foreach (['normal', 'side'] as $context) {
            remove_all_actions('themeplate_settings_' . Admin::OPTION_KEY . '_' . $context);
        }

        remove_all_actions('init');
        (new Admin(new NullLogger()))->setupHooks();
        $laterCode();
        do_action('init');

        ob_start();

        foreach (['normal', 'side'] as $context) {
            do_action('themeplate_settings_' . Admin::OPTION_KEY . '_' . $context, Admin::OPTION_KEY);
        }

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?>' . ob_get_clean(), LIBXML_NOERROR);

        $form = new DOMXPath($document);
        $offered = [];

        foreach (self::FIELDS as $setting => $field) {
            $offered[$setting] = [];
            $select = sprintf("//select[@name='%s%s']", Admin::OPTION_KEY, $field);
            $options = $form->query($select . "/option[@value!='']");

            $this->assertInstanceOf(DOMNodeList::class, $options);

            foreach ($options as $option) {
                $this->assertInstanceOf(DOMElement::class, $option);

                $offered[$setting][$option->getAttribute('value')] = $option->textContent;
            }
        }

        return $offered;
    }

    /**
     * @param array<string, string> $roles
     * @return array<string, array<string, string>>
     */
    private static function inEverySetting(array $roles): array
    {
        return array_fill_keys(array_keys(self::FIELDS), $roles);
    }

    public function test_a_callback_added_after_the_plugin_loaded_changes_every_setting(): void
    {
        $offered = $this->offeredAfter(static function () {
            add_filter('cardanopress_selectable_roles', static function (array $roles) {
                unset($roles['editor']);

                return $roles + ['administrator' => 'Administrator'];
            });
        });

        $this->assertSame(self::inEverySetting([
            'author' => 'Author',
            'contributor' => 'Contributor',
            'subscriber' => 'Subscriber',
            'administrator' => 'Administrator',
        ]), $offered);
    }

    public function test_a_role_registered_after_the_plugin_loaded_is_offered_in_every_setting(): void
    {
        $offered = $this->offeredAfter(static function () {
            add_role('vip', 'Vip');
        });

        $this->assertSame(self::inEverySetting([
            'editor' => 'Editor',
            'author' => 'Author',
            'contributor' => 'Contributor',
            'subscriber' => 'Subscriber',
            'vip' => 'Vip',
        ]), $offered);
    }

    public function test_a_callback_that_returns_nothing_leaves_the_roles_unfiltered(): void
    {
        $offered = $this->offeredAfter(static function () {
            add_filter('cardanopress_selectable_roles', '__return_null');
        });

        $this->assertSame(self::inEverySetting([
            'editor' => 'Editor',
            'author' => 'Author',
            'contributor' => 'Contributor',
            'subscriber' => 'Subscriber',
        ]), $offered);
    }
}
