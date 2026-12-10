<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Application;
use Tests\LoadDependencies;
use WP_UnitTestCase;

/**
 * The application caches the profile for the request, so each test runs in a process of its own.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ApplicationTest extends WP_UnitTestCase
{
    use LoadDependencies;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }
    }

    /** A plugin loading after CardanoPress may sign the user in once the profile has been read. */
    public function test_user_profile_follows_a_later_sign_in(): void
    {
        $userId = self::factory()->user->create();
        $application = new Application(CARDANOPRESS_FILE);

        wp_set_current_user(0);
        $this->assertSame(0, $application->userProfile()->getData('ID'));

        wp_set_current_user($userId);
        $this->assertSame($userId, $application->userProfile()->getData('ID'));
        $this->assertSame($application->userProfile(), $application->userProfile());
    }

    /** WordPress or another plugin may sign the user out once the profile has been read. */
    public function test_user_profile_follows_a_later_sign_out(): void
    {
        $userId = self::factory()->user->create();
        $application = new Application(CARDANOPRESS_FILE);

        wp_set_current_user($userId);
        $this->assertSame($userId, $application->userProfile()->getData('ID'));

        wp_set_current_user(0);
        $this->assertSame(0, $application->userProfile()->getData('ID'));
    }
}
