<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Plugin Name: CardanoPress
 * Plugin URI:  https://github.com/CardanoPress/cardanopress
 * Author:      CardanoPress
 * Author URI:  https://cardanopress.io
 * Description: Core plugin for the suite of CardanoPress plugins
 * Version:     1.36.9
 * License:     GPL-2.0-only
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Text Domain: cardanopress
 *
 * Requires at least: 5.9
 * Requires PHP:      8.2
 *
 * @package ThemePlate
 * @since   0.1.0
 */

// Accessed directly
if (! defined('ABSPATH')) {
    exit;
}

/* ==================================================
Global constants
================================================== */

if (! defined('CARDANOPRESS_FILE')) {
    define('CARDANOPRESS_FILE', __FILE__);
}

/*
 * The bundled framework needs PHP 8.2. Below it nothing else loads: other CardanoPress plugins take
 * cardanoPress() as the sign that the core is ready, and a function declared at the top level of this
 * file would exist even after an early return.
 */
// @phpstan-ignore if.alwaysFalse (PHPStan analyses for PHP 8.2 and up, the versions this check lets through)
if (version_compare(PHP_VERSION, '8.2', '<')) {
    function cardanoPressRequiresPhp(): void
    {
        if (! current_user_can(is_network_admin() ? 'manage_network_plugins' : 'activate_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: 1: required PHP version, 2: current PHP version, 3: last version for older PHP */
                    __('CardanoPress 2.0 needs PHP %1$s or higher, and this site runs PHP %2$s. CardanoPress stays inactive until PHP is updated, or reinstall CardanoPress %3$s.', 'cardanopress'), // phpcs:ignore Generic.Files.LineLength.TooLong
                    '8.2',
                    PHP_VERSION,
                    '1.36.9'
                )
            )
        );
    }

    add_action('admin_notices', 'cardanoPressRequiresPhp');
    add_action('network_admin_notices', 'cardanoPressRequiresPhp');

    return;
}

require_once __DIR__ . '/bootstrap.php';
