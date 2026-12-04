<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Loads only the shipped dependencies, the way the plugin does, and prints OK when they work on their own.
 *
 * Run in a fresh PHP process by BundledDependenciesTest; WordPress is replaced by the few stubs the
 * Jetpack autoloader calls while loading.
 *
 * @package ThemePlate
 */

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;

$root = dirname(__DIR__);

define('WP_PLUGIN_DIR', dirname($root));
define('WPMU_PLUGIN_DIR', WP_PLUGIN_DIR . '/mu-plugins');

function wp_normalize_path(string $path): string
{
    return str_replace('\\', '/', $path);
}

function trailingslashit(string $value): string
{
    return rtrim($value, '/\\') . '/';
}

/** @param mixed ...$args */
function add_action(...$args): bool
{
    return true;
}

/** @param mixed ...$args */
function add_filter(...$args): bool
{
    return true;
}

function did_action(string $hook): int
{
    return 1;
}

/**
 * @param mixed $fallback
 * @return mixed
 */
function get_option(string $option, $fallback = false)
{
    return [];
}

/** @return mixed */
function get_transient(string $transient)
{
    return false;
}

/** @param mixed $value */
function set_transient(string $transient, $value, int $expiration = 0): bool
{
    return true;
}

function is_multisite(): bool
{
    return false;
}

require $root . '/dependencies/vendor/autoload_packages.php';

$failures = [];

$client = new BlockfrostClient('preprodtester', new HandlerStack(new MockHandler([
    new Response(429),
    new Response(200, [], '{"ok":true}'),
])));
$response = $client->request('GET', 'health');

if (200 !== $response['status_code']) {
    $failures[] = 'A 429 without Retry-After was not retried: ' . json_encode($response);
}

if (! function_exists('trigger_deprecation')) {
    $failures[] = 'trigger_deprecation() is not defined';
} elseif (0 !== strpos((new ReflectionFunction('trigger_deprecation'))->getFileName(), $root . '/dependencies/')) {
    $failures[] = 'trigger_deprecation() is not defined by the bundle';
}

foreach (get_included_files() as $file) {
    if (0 === strpos($file, $root . '/vendor/')) {
        $failures[] = 'Loaded from the development vendor: ' . $file;
    }
}

echo ([] === $failures ? 'OK' : implode(PHP_EOL, $failures)) . PHP_EOL;

exit([] === $failures ? 0 : 1);
