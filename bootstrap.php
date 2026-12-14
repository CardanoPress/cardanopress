<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Loads the plugin once cardanopress.php has checked the PHP version.
 *
 * @package ThemePlate
 * @since   2.0.0
 */

// Accessed directly
if (! defined('ABSPATH')) {
    exit;
}

use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Installer;

// Load the main plugin class
require_once plugin_dir_path(CARDANOPRESS_FILE) . 'dependencies/vendor/autoload_packages.php';

function cardanoPress(): Application
{
    static $application;

    if (null === $application) {
        $application = new Application(CARDANOPRESS_FILE);
    }

    return $application;
}

// Instantiate
cardanoPress()->setupHooks();
(new Installer(cardanoPress()))->setupHooks();
