<?php

/**
 * @package ThemePlate
 */

namespace Tests;

use WP_Error;

/**
 * Keeps the test suite off the network.
 *
 * Register it after WordPress loads and before the first test runs: the test
 * library snapshots the hooks in the first test's setup and restores that
 * snapshot after every test, so only changes made before then last.
 */
class OfflineHttp
{
    public static function register(): void
    {
        // WP_Ajax_UnitTestCase unhooks these too, but its change does not survive the hook restore.
        remove_action('admin_init', '_maybe_update_core');
        remove_action('admin_init', '_maybe_update_plugins');
        remove_action('admin_init', '_maybe_update_themes');

        add_filter('pre_http_request', [self::class, 'rejectUnstubbed'], PHP_INT_MAX, 3);
    }

    /**
     * Runs after every other filter, so a test's own stub answers first.
     *
     * Reporting through _doing_it_wrong() fails the test in its post-conditions
     * even when the code under test catches exceptions, and the WP_Error lets
     * that code take its normal offline path.
     *
     * @param false|array<string, mixed>|WP_Error $response
     * @param array<string, mixed> $args
     * @return array<string, mixed>|WP_Error
     */
    public static function rejectUnstubbed($response, array $args, string $url)
    {
        if (false !== $response) {
            return $response;
        }

        $message = sprintf('Unstubbed outbound HTTP request to %s', $url);

        _doing_it_wrong(__METHOD__, $message, '');

        return new WP_Error('http_request_unstubbed', $message);
    }
}
