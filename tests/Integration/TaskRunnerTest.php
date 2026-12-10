<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\ThemePlate\Process\Tasks;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class TaskRunnerTest extends WP_UnitTestCase
{
    use LoadDependencies;

    /** @var array<string, mixed> */
    private array $request;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        $this->request = $_REQUEST;
    }

    public function tearDown(): void
    {
        $_REQUEST = $this->request;
        parent::tearDown();
    }

    public function test_ajax_request_without_an_action_still_hooks_the_runner(): void
    {
        unset($_REQUEST['action']);
        add_filter('wp_doing_ajax', '__return_true');

        $tasks = new Tasks('cardanopress_ajax_without_action');

        $this->assertNotFalse(has_action('init', [$tasks, 'maybe_run']));
        $this->assertNotFalse(has_action('shutdown', [$tasks, 'execute']));
    }
}
