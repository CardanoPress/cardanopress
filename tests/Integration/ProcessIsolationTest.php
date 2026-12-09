<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PHPUnit\Framework\ExpectationFailedException;
use WP_UnitTestCase;

class ProcessIsolationTest extends WP_UnitTestCase
{
    public function test_comparison_failures_can_leave_an_isolated_process(): void
    {
        try {
            $this->assertSame('', 'x');
        } catch (ExpectationFailedException $failure) {
            $this->assertNotEmpty(serialize($failure));

            return;
        }

        $this->fail('The comparison did not fail.');
    }
}
