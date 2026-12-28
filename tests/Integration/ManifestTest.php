<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\Psr\Log\NullLogger;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Compatibility;
use PBWebDev\CardanoPress\Manifest;
use Tests\LoadDependencies;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

class ManifestTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private Compatibility $compatibility;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        new Application(CARDANOPRESS_FILE);
        $this->compatibility = new Compatibility(new NullLogger());
        $this->compatibility->load();

        unset($GLOBALS['wp_scripts'], $GLOBALS['wp_styles']);
        (new Manifest(dirname(__DIR__, 2) . '/assets/dist', '1.2.3'))->setupHooks();
    }

    public function tearDown(): void
    {
        unset($GLOBALS['wp_scripts'], $GLOBALS['wp_styles']);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function frontEndData(): array
    {
        do_action('wp_enqueue_scripts');

        $script = (string) wp_scripts()->get_data('cardanopress-script', 'data');

        return json_decode(substr($script, strlen('var cardanoPress = '), -1), true);
    }

    public function test_the_shipped_default_gateway_is_paced(): void
    {
        $this->assertSame('https://ipfs.filebase.io/ipfs', $this->frontEndData()['pacedGateway']);
    }

    /** @return array<string, array{mixed, string}> */
    public function for_paced_gateway(): array
    {
        $default = 'https://ipfs.filebase.io/ipfs';

        return [
            'valid custom gateway' => ['https://gateway.example.com/ipfs', ''],
            'valid look-alike of the default' => ['https://ipfs.filebase.io/a/ipfs', ''],
            'invalid gateway falls back to the default' => ['https://gateway.example.com', $default],
            'not a string falls back to the default' => [null, $default],
            'the default with a trailing slash' => ["$default/", $default],
        ];
    }

    /**
     * @dataProvider for_paced_gateway
     * @param mixed $gateway
     */
    public function test_only_the_default_gateway_is_paced($gateway, string $expected): void
    {
        add_filter('cardanopress_ipfs_gateway', fn () => $gateway);

        $this->assertSame($expected, $this->frontEndData()['pacedGateway']);
    }

    private function footerScripts(): string
    {
        ob_start();
        wp_print_footer_scripts();

        return (string) ob_get_clean();
    }

    /** The browser runs modules in print order, and the main script first waits for the wallet code it imports. */
    public function test_the_pacing_script_is_printed_ahead_of_the_main_script(): void
    {
        do_action('wp_enqueue_scripts');
        // An extension's script may ask for the main script before the page's own footer does.
        wp_enqueue_script('an-extension', 'https://example.org/extension.js', ['cardanopress-script'], '1', true);
        wp_enqueue_script('cardanopress-notification');

        $tags = new WP_HTML_Tag_Processor($this->footerScripts());
        $modules = [];

        while ($tags->next_tag('script')) {
            if ('module' === $tags->get_attribute('type')) {
                $modules[] = $tags->get_attribute('id');
            }
        }

        $this->assertSame(
            ['cardanopress-pacing-js', 'cardanopress-script-js', 'cardanopress-notification-js'],
            $modules
        );
    }

    public function test_the_pacing_script_is_left_out_with_a_compatibility_issue(): void
    {
        $this->compatibility->addIssue('html5');
        do_action('wp_enqueue_scripts');
        wp_enqueue_script('cardanopress-script');

        $scripts = $this->footerScripts();

        $this->assertStringNotContainsString('cardanopress-pacing', $scripts);
        $this->assertStringNotContainsString('cardanopress-script', $scripts);
    }
}
