<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Boots WordPress the way a front-end request does, with CardanoPress active and a plugin that loads after it
 * and replaces `wp_mail()`, and prints OK when the later plugin's `wp_mail()` is the one defined.
 *
 * Run in a fresh PHP process by PluggableReplacementTest; pass `network` to activate both plugins network-wide.
 * The database changes stay in a transaction that is never committed.
 *
 * @package ThemePlate
 */

$networkWide = 'network' === ($argv[1] ?? '');

// WordPress skips plugin folders whose names start with a dot, as a worktree's may.
$pluginsDir = sys_get_temp_dir() . '/cardanopress-pluggable-' . getmypid();
$laterPlugin = 'later-mail/later-mail.php';
$laterFile = $pluginsDir . '/' . $laterPlugin;

mkdir(dirname($laterFile), 0777, true);
symlink(dirname(__DIR__), $pluginsDir . '/cardanopress');
file_put_contents($laterFile, implode(PHP_EOL, [
    '<?php',
    '/**',
    ' * Plugin Name: Later Mail',
    ' */',
    'if (! function_exists(\'wp_mail\')) {',
    '    function wp_mail($to, $subject, $message, $headers = \'\', $attachments = []) {',
    '        return true;',
    '    }',
    '}',
    '',
]));
register_shutdown_function(static function () use ($pluginsDir, $laterFile): void {
    unlink($laterFile);
    rmdir(dirname($laterFile));
    unlink($pluginsDir . '/cardanopress');
    rmdir($pluginsDir);
});

$plugins = ['cardanopress/cardanopress.php', $laterPlugin];

define('WP_PLUGIN_DIR', $pluginsDir);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);

if ($networkWide) {
    define('MULTISITE', true);
    define('SUBDOMAIN_INSTALL', false);
    $GLOBALS['base'] = '/';
    $GLOBALS['wp_filter']['pre_site_option_active_sitewide_plugins'][10][] = [
        'function' => static function () use ($plugins): array {
            return array_fill_keys($plugins, time());
        },
        'accepted_args' => 0,
    ];
}

$GLOBALS['wp_filter']['pre_option_active_plugins'][10][] = [
    'function' => static function () use ($networkWide, $plugins): array {
        return $networkWide ? [] : $plugins;
    },
    'accepted_args' => 0,
];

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

$problems = [];

if (! function_exists('cardanoPress')) {
    $problems[] = 'CardanoPress is not loaded.';
}

$definedIn = (string) (new ReflectionFunction('wp_mail'))->getFileName();

if (realpath($definedIn) !== realpath($laterFile)) {
    $problems[] = 'wp_mail() is defined in ' . $definedIn;
}

echo $problems ? implode(PHP_EOL, $problems) : 'OK';
