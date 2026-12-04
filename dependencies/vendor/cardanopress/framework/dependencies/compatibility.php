<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * @package ThemePlate
 * @since   2.0.0
 */

if (! interface_exists('Psr\Log\LoggerInterface')) {
    class_alias('CardanoPress\Dependencies\Psr\Log\LoggerInterface', 'Psr\Log\LoggerInterface');
} else {
    class_alias('Psr\Log\LoggerInterface', 'CardanoPress\Dependencies\Psr\Log\LoggerInterface');
}

// Composer "files" of the bundled packages are not autoloaded through Mozart, so load them here.
require_once __DIR__ . '/Symfony/Polyfill/Php80/bootstrap.php';

// The bundled Guzzle calls symfony/deprecation-contracts' global function, which cannot be prefixed.
if (! function_exists('trigger_deprecation')) {
    /**
     * @param mixed ...$args
     */
    function trigger_deprecation(string $package, string $version, string $message, ...$args): void
    {
        @trigger_error(
            ($package || $version ? "Since $package $version: " : '') . ($args ? vsprintf($message, $args) : $message),
            E_USER_DEPRECATED
        );
    }
}
