<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Boots WordPress the way a standalone script does, without the test bootstrap or the admin file helpers,
 * activates the plugin, and prints OK when it is active and its logs folder is protected.
 *
 * Run in a fresh PHP process by ScriptActivationTest; pass `network` to activate it network-wide. The database
 * changes stay in a transaction that is never committed.
 *
 * @package ThemePlate
 */

$networkWide = 'network' === ($argv[1] ?? '');

// WordPress skips plugin folders whose names start with a dot, as a worktree's may.
$pluginsDir = sys_get_temp_dir() . '/cardanopress-activation-' . getmypid();
mkdir($pluginsDir);
symlink(dirname(__DIR__), $pluginsDir . '/cardanopress');
register_shutdown_function(static function () use ($pluginsDir): void {
    unlink($pluginsDir . '/cardanopress');
    rmdir($pluginsDir);
});

define('WP_PLUGIN_DIR', $pluginsDir);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);

if ($networkWide) {
    define('MULTISITE', true);
    define('SUBDOMAIN_INSTALL', false);
    $GLOBALS['base'] = '/';
}

require getcwd() . '/.cache/wp-tests-config.php';

$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
$_SERVER['SERVER_NAME'] = WP_TESTS_DOMAIN;
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

$GLOBALS['wp_filter']['muplugins_loaded'][0][] = [
    'function' => static function (): void {
        $GLOBALS['wpdb']->query('START TRANSACTION');
    },
    'accepted_args' => 0,
];

require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if (function_exists('WP_Filesystem')) {
    echo 'The admin file helpers are already loaded, so this run proves nothing.';
    exit(1);
}

$plugin = 'cardanopress/cardanopress.php';
$logsDir = WP_CONTENT_DIR . '/cardanopress-logs';
$guards = [$logsDir . '/.htaccess', $logsDir . '/index.php'];

array_map('wp_delete_file', $guards);

$result = activate_plugin($plugin, '', $networkWide);
$problems = [];

if (is_wp_error($result)) {
    $problems[] = $result->get_error_message();
}

if (! ($networkWide ? is_plugin_active_for_network($plugin) : is_plugin_active($plugin))) {
    $problems[] = 'The plugin is not active.';
}

foreach ($guards as $guard) {
    if (! file_exists($guard)) {
        $problems[] = 'Missing ' . basename($guard);
    }
}

array_map('wp_delete_file', $guards);

echo $problems ? implode(PHP_EOL, $problems) : 'OK';
