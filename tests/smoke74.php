<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * PHP 7.4 smoke check: CardanoPress 2.0 needs PHP 8.2, yet a PHP 7.4 site can still load its files,
 * through an in-place update that skipped WordPress's PHP check, or through another CardanoPress
 * plugin's autoloader. Run it on PHP 7.4: php tests/smoke74.php
 *
 * Plain PHP, without WordPress or PHPUnit: the few WordPress functions the plugin file calls are
 * stubbed below. It prints one line per check (PASS, FAIL or SKIP) and exits non-zero when any check
 * fails, when PHP reports an error, or when the script dies before its last check.
 *
 * @package ThemePlate
 */

$root = dirname(__DIR__);
$failed = false;
/** @var bool $finished set by the last line; the shutdown hook reads it through the reference */
$finished = false;
$errors = [];
/** @var array<string, string[]> $actions hook name => callbacks registered through the add_action() stub */
$actions = [];

// Fatal and parse errors never reach a catch block in this script; report them on the way out.
register_shutdown_function(static function () use (&$finished): void {
    if ($finished) {
        return;
    }

    $error = error_get_last();

    echo 'FAIL fatal: ', null === $error
        ? 'the script stopped before its last check'
        : $error['message'] . ' in ' . $error['file'] . ':' . $error['line'], PHP_EOL;

    exit(1);
});

set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$errors): bool {
    $errors[] = $message . ' in ' . $file . ':' . $line;

    return true;
});

$check = static function (string $name, callable $run) use (&$failed): void {
    try {
        $detail = $run();
        echo 'PASS ', $name, ': ', $detail, PHP_EOL;
    } catch (Throwable $error) {
        $failed = true;
        echo 'FAIL ', $name, ': ', get_class($error), ': ', $error->getMessage(), PHP_EOL;
    }
};

/** @param string[] $files */
$relative = static function (array $files) use ($root): array {
    return array_map(static function (string $file) use ($root): string {
        return substr($file, strlen($root) + 1);
    }, array_values($files));
};

define('ABSPATH', $root . '/');

function add_action(string $hook, string $callback): bool
{
    $GLOBALS['actions'][$hook][] = $callback;

    return true;
}

function __(string $text, string $domain): string
{
    return $text;
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

function current_user_can(string $capability): bool
{
    return 'activate_plugins' === $capability;
}

function is_network_admin(): bool
{
    return false;
}

if (version_compare(PHP_VERSION, '8.2', '>=')) {
    echo 'SKIP bail: PHP ', PHP_VERSION, ' loads the plugin; run this on PHP 7.4', PHP_EOL;
} else {
    $check('bail', static function () use ($root, $relative): string {
        $before = get_included_files();
        $returned = require $root . '/cardanopress.php';
        $loaded = $relative(array_diff(get_included_files(), $before));

        // A bare return hands the require back null; running to the end would give 1.
        if (null !== $returned) {
            throw new RuntimeException('cardanopress.php did not return early');
        }

        if (['cardanopress.php'] !== $loaded) {
            throw new RuntimeException('it also loaded ' . implode(', ', array_diff($loaded, ['cardanopress.php'])));
        }

        if (function_exists('cardanoPress')) {
            throw new RuntimeException('cardanoPress() exists, so other plugins would take the core as ready');
        }

        foreach (['admin_notices', 'network_admin_notices'] as $hook) {
            if (['cardanoPressRequiresPhp'] !== ($GLOBALS['actions'][$hook] ?? [])) {
                throw new RuntimeException('the PHP notice is not on ' . $hook);
            }
        }

        return 'cardanopress.php returned early and registered only its notice';
    });

    $check('notice', static function (): string {
        ob_start();
        cardanoPressRequiresPhp();
        $notice = (string) ob_get_clean();

        foreach (['needs PHP 8.2 or higher', 'runs PHP ' . PHP_VERSION, 'CardanoPress 1.36.9'] as $expected) {
            if (false === strpos($notice, $expected)) {
                throw new RuntimeException('the notice does not say "' . $expected . '": ' . $notice);
            }
        }

        return strip_tags($notice);
    });
}

/*
 * Other CardanoPress plugins look for core's classes through their own Jetpack autoloader, which reads the
 * manifests under the plugin root's vendor/ and requires the files they list.
 */
$classmap = require $root . '/vendor/composer/jetpack_autoload_classmap.php';
$filemap = require $root . '/vendor/composer/jetpack_autoload_filemap.php';

spl_autoload_register(static function (string $class) use ($classmap): void {
    if (isset($classmap[$class])) {
        require $classmap[$class]['path'];
    }
});

$check('readiness classes', static function () use ($root, $filemap, $relative): string {
    $before = get_included_files();

    foreach ($filemap as $file) {
        require_once $file['path'];
    }

    // The checks other CardanoPress plugins run before they take the core as ready.
    foreach (['PBWebDev\CardanoPress\Blockfrost', 'PBWebDev\CardanoPress\Admin'] as $class) {
        if (! class_exists($class)) {
            throw new RuntimeException($class . ' did not load');
        }
    }

    $framework = 'dependencies/vendor/cardanopress/framework/';
    $expected = [
        $framework . 'dependencies/compatibility.php',
        $framework . 'dependencies/Psr/Log/LoggerInterface.php',
        $framework . 'dependencies/Symfony/Polyfill/Php80/bootstrap.php',
        'src/Blockfrost.php',
        $framework . 'src/Foundation/AbstractBlockfrost.php',
        $framework . 'src/SharedBase.php',
        $framework . 'src/Interfaces/BlockfrostInterface.php',
        $framework . 'src/Traits/Loggable.php',
        'src/Admin.php',
        $framework . 'src/Foundation/AbstractAdmin.php',
        $framework . 'src/Interfaces/AdminInterface.php',
        $framework . 'src/Interfaces/HookInterface.php',
        $framework . 'src/Traits/HasData.php',
    ];
    $loaded = $relative(array_diff(get_included_files(), $before));
    $unexpected = array_diff($loaded, $expected);

    if ([] !== $unexpected) {
        throw new RuntimeException('also loaded ' . implode(', ', $unexpected));
    }

    return count($loaded) . ' files, none from src/Chain/';
});

$check('core classes', static function () use ($root, $classmap): string {
    $classes = [];
    $src = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));

    foreach ($src as $file) {
        if ('php' === $file->getExtension() && 'index.php' !== $file->getFilename()) {
            $path = substr($file->getPathname(), strlen($root . '/src/'), -4);
            $classes[] = 'PBWebDev\CardanoPress\\' . str_replace('/', '\\', $path);
        }
    }

    // The bundle's classmap is all the autoloader knows: a class missing from it never loads on a site.
    $unmapped = array_diff($classes, array_keys($classmap));

    if ([] !== $unmapped) {
        throw new RuntimeException('not in the bundled classmap: ' . implode(', ', $unmapped));
    }

    foreach ($classes as $class) {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            throw new RuntimeException($class . ' did not load');
        }
    }

    $chain = array_filter(get_included_files(), static function (string $file): bool {
        return false !== strpos($file, '/src/Chain/');
    });

    if ([] !== $chain) {
        throw new RuntimeException('loaded ' . implode(', ', $chain));
    }

    return count($classes) . ' classes loaded, none from src/Chain/';
});

$check('syntax', static function () use ($root): string {
    $skipped = ['.cache', '.git', 'dependencies', 'node_modules', 'vendor'];
    $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator(
        $directory,
        static function (SplFileInfo $file) use ($root, $skipped): bool {
            return ! ($file->isDir() && $root === $file->getPath() && in_array($file->getFilename(), $skipped, true));
        }
    );
    $count = 0;

    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if ('php' !== $file->getExtension()) {
            continue;
        }

        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $status);

        if (0 !== $status) {
            throw new RuntimeException(implode(' ', $output));
        }

        $count++;
    }

    return $count . ' files parse on PHP ' . PHP_VERSION;
});

foreach ($errors as $error) {
    $failed = true;
    echo 'FAIL php error: ', $error, PHP_EOL;
}

$finished = true;

exit($failed ? 1 : 0);
