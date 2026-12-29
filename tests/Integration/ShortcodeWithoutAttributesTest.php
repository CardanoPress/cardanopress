<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Shortcode;
use Tests\LoadDependencies;
use WP_UnitTestCase;

/**
 * WordPress 6.4 and older pass an empty string for a shortcode without attributes, newer versions an empty
 * array. The WordPress these tests run on never passes the string, so they call the registered callbacks.
 */
class ShortcodeWithoutAttributesTest extends WP_UnitTestCase
{
    use LoadDependencies;

    /** @var array<string, callable> */
    private array $registered;

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();

        if (! defined('CARDANOPRESS_FILE')) {
            define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
        }

        $this->registered = $GLOBALS['shortcode_tags'];

        new Application(CARDANOPRESS_FILE);
        (new Shortcode())->setupHooks();
    }

    public function tearDown(): void
    {
        $GLOBALS['shortcode_tags'] = $this->registered;
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public function for_shortcode(): array
    {
        $content = '%S><p>inner text</p>%w';

        return [
            'option' => ['cardanopress_option', ''],
            'template' => ['cardanopress_template', ''],
            'template_if' => ['cardanopress_template_if', 'inner text'],
            'userprofile' => ['cardanopress_userprofile', ''],
            'delegationpool' => ['cardanopress_delegationpool', ''],
            'wallet_balance' => ['cardanopress_wallet_balance', ''],
            'pooldelegation' => [
                'cardanopress_component_pooldelegation',
                '<div x-data="poolDelegation"' . $content . '</div>',
            ],
            'paymentform' => [
                'cardanopress_component_paymentform',
                '<form x-data="paymentForm"' . $content . '</form>',
            ],
            'splitform' => [
                'cardanopress_component_splitform',
                '<form x-data="splitForm"' . $content . '</form>',
            ],
        ];
    }

    /** @dataProvider for_shortcode */
    public function test_an_empty_string_reads_as_an_empty_list(string $tag, string $format): void
    {
        $this->assertReadsAsEmptyList($tag, $format);
    }

    /**
     * The connect modal calls cardanoPress(), which stays undefined for the rest of the suite.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_an_empty_string_reads_as_an_empty_list_for_the_cardanopress_component(): void
    {
        eval('function cardanoPress() { return \PBWebDev\CardanoPress\Application::getInstance(); }');

        $this->assertReadsAsEmptyList(
            'cardanopress_component_cardanopress',
            '<div %a><p>inner text</p>%a</div><!-- x-data="cardanoPress" -->'
        );
    }

    /** An outside class may override a method with the released signature and read all that WordPress passes. */
    public function test_the_method_gets_the_content_and_the_shortcode_tag(): void
    {
        $tag = 'cardanopress_template_if';
        $shortcode = new class extends Shortcode {
            /** @var array<int, mixed> */
            public array $received = [];

            public function doTemplateIf(array $attributes, ?string $content = null): string
            {
                $this->received = func_get_args();

                return '';
            }
        };

        $shortcode->setupHooks();

        $this->callShortcode($tag, '');
        $this->assertSame([[], 'inner text', $tag], $shortcode->received);

        do_shortcode('[' . $tag . ' condition="isConnected"]inner text[/' . $tag . ']');
        $this->assertSame([['condition' => 'isConnected'], 'inner text', $tag], $shortcode->received);
    }

    private function assertReadsAsEmptyList(string $tag, string $format): void
    {
        $output = $this->callShortcode($tag, '');

        $this->assertStringMatchesFormat($format, $output);
        $this->assertSame($this->callShortcode($tag, []), $output);
    }

    /** @param array<string, string>|string $attributes */
    private function callShortcode(string $tag, $attributes): string
    {
        return call_user_func($GLOBALS['shortcode_tags'][$tag], $attributes, 'inner text', $tag);
    }
}
