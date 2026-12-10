<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Application;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class LoggerTest extends WP_UnitTestCase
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

    public function test_logger_reads_the_salt_only_when_it_writes(): void
    {
        $reads = 0;
        $count = static function (string $salt) use (&$reads): string {
            $reads++;

            return $salt;
        };

        $application = new Application(CARDANOPRESS_FILE);
        add_filter('salt', $count);

        $logger = $application->logger('deferred');
        $this->assertSame(0, $reads, 'logger() read the salt before anything was written');

        $logger->info('first write');
        $this->assertSame(1, $reads);

        $logger->info('second write');
        $this->assertSame(1, $reads);

        remove_filter('salt', $count);

        $name = hash_hmac('sha256', 'deferred_' . gmdate('Y-m-d'), wp_salt('secure_auth'));
        $file = WP_CONTENT_DIR . '/cardanopress-logs/' . gmdate('Y/m/d') . '/' . $name . '.log';

        $this->assertFileExists($file);
        $this->assertSame(2, substr_count((string) file_get_contents($file), ' > '));
        unlink($file);
    }
}
