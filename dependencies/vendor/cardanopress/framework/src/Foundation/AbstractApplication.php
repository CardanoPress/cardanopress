<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace CardanoPress\Foundation;

use CardanoPress\Dependencies\Psr\Log\AbstractLogger;
use CardanoPress\Dependencies\Psr\Log\LoggerInterface;
use CardanoPress\Dependencies\ThemePlate\Logger;
use CardanoPress\Interfaces\ApplicationInterface;
use CardanoPress\Interfaces\HookInterface;
use CardanoPress\SharedBase;

abstract class AbstractApplication extends SharedBase implements ApplicationInterface, HookInterface
{
    protected string $pluginFile;
    /** @var array<string, string> */
    protected array $data;
    protected Logger $logger;

    public function __construct(string $pluginFile)
    {
        if (! function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $this->pluginFile = $pluginFile;
        $this->data = get_plugin_data($pluginFile, false, false);
        $this->logger = new Logger('cardanopress-logs');

        // CardanoPress 1.21.0 to 1.36.6 read the current user while plugins load.
        if (
            'cardanopress' === $this->getData('TextDomain') &&
            version_compare($this->getData('Version'), '1.36.7', '<') &&
            ! function_exists('wp_get_current_user')
        ) {
            require_once ABSPATH . 'wp-includes/pluggable.php';
        }

        $this->initialize();
    }

    public function getData(string $key): string
    {
        return $this->data[$key] ?? '';
    }

    public function getPluginFile(): string
    {
        return $this->pluginFile;
    }

    public function logger(string $channel): LoggerInterface
    {
        $data = $channel . '_' . gmdate('Y-m-d');
        $resolve = function () use ($data): LoggerInterface {
            if (! function_exists('wp_hash')) {
                require_once ABSPATH . 'wp-includes/pluggable.php';
            }

            $name = hash_hmac('sha256', $data, wp_salt('secure_auth'));

            return $this->logger->channel($name);
        };

        return new class ($resolve) extends AbstractLogger {
            /** @var callable(): LoggerInterface */
            private $resolve;
            private ?LoggerInterface $logger = null;

            public function __construct(callable $resolve)
            {
                $this->resolve = $resolve;
            }

            public function log($level, $message, array $context = array()): void
            {
                if (null === $this->logger) {
                    $this->logger = ($this->resolve)();
                }

                $this->logger->log($level, $message, $context);
            }
        };
    }
}
