<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use DOMDocument;
use PBWebDev\CardanoPress\Application;
use PBWebDev\CardanoPress\Helpers\OutputHelper;
use Tests\LoadDependencies;
use WP_UnitTestCase;

class AssetMetadataTest extends WP_UnitTestCase
{
    use LoadDependencies;

    private const FAMILY = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    private const FLAG = "\u{1F1E6}\u{1F1FA}";

    public function setUp(): void
    {
        parent::setUp();
        $this->loadDependencies();
    }

    /** @param array<string, mixed> $variables */
    private function render(string $part, array $variables): string
    {
        extract($variables);
        ob_start();

        try {
            include getcwd() . "/templates/part/$part.php";
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** What the circle of a rendered image template shows, or null when it draws none. */
    private function circle(string $html): ?string
    {
        if (1 !== preg_match('~aria-label="[^"]*"\s*>(.*?)</div>~s', $html, $matches)) {
            return null;
        }

        return trim($matches[1], " \n");
    }

    /** @return array<string, array{string, string}> */
    public function for_circle(): array
    {
        return [
            'Latin' => ['Kermage', 'K'],
            'Latin with an accent' => ["\u{C9}mile", "\u{C9}"],
            'Greek' => ["\u{3A9}mega", "\u{3A9}"],
            'Japanese' => ["\u{685C}token", "\u{685C}"],
            'separate accent' => ["e\u{301}mile", "e\u{301}"],
            'emoji' => ["\u{1F600}face", "\u{1F600}"],
            'family emoji' => [self::FAMILY . 'x', self::FAMILY],
            'flag' => [self::FLAG . 'x', self::FLAG],
            'space first' => [' Kermage', 'K'],
            'no-break space first' => ["\u{A0}Kermage", 'K'],
            'control character first' => ["\x01Kermage", 'K'],
            'zero-width space first' => ["\u{200B}Kermage", 'K'],
            'accent without a letter first' => ["\u{301}Kermage", 'K'],
            'only spaces' => [" \u{A0}", '?'],
            'invalid first byte' => ["\xFFKermage", '?'],
            'invalid later byte' => ["Kermage\xFF", '?'],
            'zero' => ['0', '0'],
            'markup' => ['<b>x', '&lt;'],
        ];
    }

    /** @dataProvider for_circle */
    public function test_circle_shows_the_first_visible_character(string $name, string $expected): void
    {
        $byAsset = $this->render('asset-image', ['asset' => ['packed_name' => $name]]);
        $byLabel = $this->render('asset-image', ['asset' => [], 'label' => $name]);
        $byPool = $this->render('pool-image', ['pool' => ['name' => $name]]);

        $this->assertSame($expected, $this->circle($byAsset));
        $this->assertSame($expected, $this->circle($byLabel));
        $this->assertSame($expected, $this->circle($byPool));
        $this->assertSame($expected, esc_html(OutputHelper::initial($name)));
    }

    public function test_asset_without_an_image_and_a_name_draws_nothing(): void
    {
        $this->assertSame('', $this->render('asset-image', ['asset' => ['packed_name' => '']]));
        $this->assertSame('', $this->render('asset-image', ['asset' => []]));
    }

    public function test_empty_label_falls_back_to_the_asset_name(): void
    {
        $asset = ['packed_name' => 'Kermage'];

        foreach (['', null, false] as $label) {
            $this->assertSame('K', $this->circle($this->render('asset-image', compact('asset', 'label'))));
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function for_pool_without_a_name(): array
    {
        return [
            'no name' => [['ticker' => 'X']],
            'null' => [['name' => null]],
            'empty' => [['name' => '']],
        ];
    }

    /**
     * @dataProvider for_pool_without_a_name
     * @param array<string, mixed> $pool
     */
    public function test_pool_without_a_name_shows_a_question_mark(array $pool): void
    {
        $this->assertSame('?', $this->circle($this->render('pool-image', compact('pool'))));

        $pool['extended']['info']['url_png_icon_64x64'] = 'https://example.com/icon.png';

        $this->assertStringContainsString('alt=""', $this->render('pool-image', compact('pool')));
    }

    /**
     * The card calls cardanoPress(), which stays undefined for the rest of the suite, so only isolated tests
     * can render it.
     *
     * @param array<int|string, mixed> $metadata
     */
    private function card(array $metadata): string
    {
        if (! function_exists('cardanoPress')) {
            if (! defined('CARDANOPRESS_FILE')) {
                define('CARDANOPRESS_FILE', dirname(__DIR__, 2) . '/cardanopress.php');
            }

            new Application(CARDANOPRESS_FILE);
            eval('function cardanoPress() { return \PBWebDev\CardanoPress\Application::getInstance(); }');
        }

        return $this->render('collection-item', ['asset' => [
            'packed_name' => 'Kermage',
            'quantity' => 1,
            'onchain_metadata' => $metadata,
        ]]);
    }

    /** @param array<string, array{string, mixed, string}> $cases */
    private function assertCardShows(array $cases): void
    {
        $shown = [];

        foreach ($cases as $case => [$key, $value]) {
            $label = preg_quote(ucfirst($key), '~');

            $this->assertSame(1, preg_match("~<b>$label:</b>(.*?)</p>~s", $this->card([$key => $value]), $matches));
            $shown[$case] = trim($matches[1], " \n");
        }

        $this->assertSame(array_map('esc_html', array_column($cases, 2)), array_values($shown));
    }

    /** @return array<string, array{string, mixed, string}> */
    public function for_unchanged_value(): array
    {
        $traits = [str_repeat('a', 64), str_repeat('b', 64), 'c'];

        return [
            'text' => ['type', 'Bear & <b>Cub</b>', 'Bear & <b>Cub</b>'],
            'long text' => ['type', str_repeat('a', 5000), str_repeat('a', 5000)],
            'text zero' => ['type', '0', '0'],
            'number' => ['edition', 7, '7'],
            'number zero' => ['edition', 0, '0'],
            'negative number' => ['edition', -5, '-5'],
            'fraction' => ['edition', 1.5, '1.5'],
            'null' => ['type', null, ''],
            'empty text' => ['type', '', ''],
            'empty list or map' => ['traits', [], ''],
            'list' => ['traits', ['Star Suit', 'Belt', 'Sword'], 'Star Suit, Belt, Sword'],
            'list of one' => ['traits', ['Belt'], 'Belt'],
            'list with numbers and empty text' => ['traits', [1, '', '0', 2.5], '1, , 0, 2.5'],
            'list of 64-byte texts' => ['traits', $traits, implode(', ', $traits)],
            'long list' => ['traits', array_fill(0, 500, 'Belt'), implode(', ', array_fill(0, 500, 'Belt'))],
        ];
    }

    /**
     * @dataProvider for_unchanged_value
     * @param mixed $value
     */
    public function test_plain_value_or_list_reads_as_it_is(string $key, $value, string $expected): void
    {
        $this->assertSame($expected, OutputHelper::metadataText($value, $key));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_card_shows_plain_values_and_lists_as_they_are(): void
    {
        $this->assertCardShows($this->for_unchanged_value());
    }

    /** @return array<string, array{string, mixed, string}> */
    public function for_changed_value(): array
    {
        $cid = 'QmRhTTbUrPYEw3mJGGhQqQST9k86v1DPBiTTWJGKDJsVFw';
        $file = ['mediaType' => 'image/png', 'name' => 'Cover', 'src' => "ipfs://$cid"];
        $song = ['mediaType' => 'audio/mpeg', 'name' => 'Song', 'src' => ['ipfs://', $cid]];
        $first = 'https://example.com/' . str_repeat('a', 44);
        $shorter = 'https://example.com/' . str_repeat('a', 41);

        return [
            'true' => ['burnt', true, 'true'],
            'false' => ['burnt', false, 'false'],
            'list with true and false' => ['traits', [true, false], 'true, false'],
            'map' => ['attributes', ['edition' => 1, 'rarity' => 'rare'], 'edition: 1, rarity: rare'],
            'map with null and zero' => ['attributes', ['a' => null, 'b' => '0'], 'a: , b: 0'],
            'null in a map in a map' => ['attributes', ['a' => ['b' => null]], 'a: (b: )'],
            'one file' => ['files', [$file], "mediaType: image/png, name: Cover, src: ipfs://$cid"],
            'two files, one address in pieces' => [
                'files',
                [$song, $file],
                "mediaType: audio/mpeg, name: Song, src: ipfs://$cid; "
                    . "mediaType: image/png, name: Cover, src: ipfs://$cid",
            ],
            'one file without a list' => ['files', $song, "mediaType: audio/mpeg, name: Song, src: ipfs://$cid"],
            'traits by name' => [
                'attributes',
                [['trait_type' => 'Eyes', 'value' => 'Red'], ['trait_type' => 'Hat', 'value' => 'None']],
                'trait_type: Eyes, value: Red; trait_type: Hat, value: None',
            ],
            'maps in a map' => [
                'strings',
                ['de-CH' => ['name' => 'Bild', 'description' => ['Ein', 'Bild']], 'it-IT' => ['name' => 'Foto']],
                'de-CH: (name: Bild, description: Ein Bild), it-IT: (name: Foto)',
            ],
            'list in a map' => ['attributes', ['colors' => ['red', 'blue']], 'colors: (red, blue)'],
            'src in pieces' => ['src', ['ipfs://', $cid], "ipfs://$cid"],
            'logo in pieces' => ['logo', [$first, 'b/c.png'], $first . 'b/c.png'],
            'image in pieces' => ['files', [['image' => ['ipfs://', $cid]]], "image: ipfs://$cid"],
            'drawing in pieces' => [
                'logo',
                ['data:image/svg+xml;utf8,<svg xmlns="x" ', 'xmlns:xlink="y"><path style="', 'fill:red"/></svg>'],
                'data:image/svg+xml;utf8,<svg xmlns="x" xmlns:xlink="y"><path style="fill:red"/></svg>',
            ],
            'address without slashes after another' => ['src', ["ipfs:$cid", "ipfs:$cid"], "ipfs:$cid, ipfs:$cid"],
            'two addresses' => ['src', ["ipfs://$cid", $first], "ipfs://$cid, $first"],
            'two addresses, the first of 64 bytes' => ['src', [$first, "ipfs://$cid"], "$first, ipfs://$cid"],
            'two addresses, the first of 61 bytes' => ['src', [$shorter, "ipfs://$cid"], "$shorter, ipfs://$cid"],
            'two addresses in a file' => [
                'files',
                [['src' => [$first, "ipfs://$cid"]]],
                "src: ($first, ipfs://$cid)",
            ],
            'first piece of 60 bytes' => ['description', [str_repeat('a', 60), 'b'], str_repeat('a', 60) . ' b'],
            'first piece of 61 bytes' => ['description', [str_repeat('a', 61), 'b'], str_repeat('a', 61) . 'b'],
            'first piece of 64 bytes' => ['description', [str_repeat('a', 64), 'b'], str_repeat('a', 64) . 'b'],
            'first piece of 65 bytes' => ['description', [str_repeat('a', 65), 'b'], str_repeat('a', 65) . ' b'],
            'pieces of 63 bytes and 21 letters' => [
                'description',
                [str_repeat("\u{685C}", 21), "\u{685C}"],
                str_repeat("\u{685C}", 22),
            ],
            'one short piece among full ones' => [
                'description',
                [str_repeat('a', 64), 'b', 'c'],
                str_repeat('a', 64) . ' b c',
            ],
            'description with an empty line' => ['description', ['One.', '', 'Two.'], 'One. Two.'],
            'description in lines' => ['description', ['One line.', 'And one more.'], 'One line. And one more.'],
            'description and name of one piece' => [
                'files',
                [['description' => ['Text'], 'name' => ['Cover']]],
                'description: Text, name: Cover',
            ],
            'description with a number' => ['description', ['Text', 1], 'Text, 1'],
            'empty lists and maps in a map' => ['attributes', ['a' => [], 'b' => 1, 'c' => [[], []]], 'b: 1'],
            'nothing but empty entries in a map' => ['attributes', ['a' => [[], [[]]], 'b' => ['', null]], ''],
            'list of empty lists' => ['traits', [[], []], ''],
            'empty lists in a list' => ['traits', [['a' => 1], [[], []], ['b' => 2]], 'a: 1; b: 2'],
        ];
    }

    /**
     * @dataProvider for_changed_value
     * @param mixed $value
     */
    public function test_nested_or_split_value_reads_as_text(string $key, $value, string $expected): void
    {
        $this->assertSame($expected, OutputHelper::metadataText($value, $key));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_card_shows_nested_and_split_values_as_text(): void
    {
        $this->assertCardShows($this->for_changed_value());
    }

    /** @return mixed */
    private function nested(int $levels)
    {
        $value = 'end';

        for ($level = 0; $level < $levels; $level++) {
            $value = ['a' => $value];
        }

        return $value;
    }

    public function test_only_five_levels_are_shown(): void
    {
        $this->assertSame('a: (a: (a: (a: (a: end))))', OutputHelper::metadataText($this->nested(5)));
        $this->assertSame('a: (a: (a: (a: (a: (...)))))', OutputHelper::metadataText($this->nested(6)));
        $this->assertSame('a: (a: (a: (a: (a: (...)))))', OutputHelper::metadataText($this->nested(500)));
    }

    public function test_empty_list_below_the_fifth_level_is_left_out(): void
    {
        $value = ['a' => ['a' => ['a' => ['a' => ['a' => [], 'b' => 1]]]]];

        $this->assertSame('a: (a: (a: (a: (b: 1))))', OutputHelper::metadataText($value));
    }

    public function test_text_in_pieces_is_not_a_level(): void
    {
        $value = ['a' => ['a' => ['a' => ['a' => ['description' => [str_repeat('b', 64), 'c']]]]]];

        $this->assertSame(
            'a: (a: (a: (a: (description: ' . str_repeat('b', 64) . 'c))))',
            OutputHelper::metadataText($value)
        );
    }

    public function test_long_nested_value_is_shortened(): void
    {
        $this->assertSame(
            'src: ' . str_repeat('a', 995),
            OutputHelper::metadataText([['src' => str_repeat('a', 995)]], 'files')
        );
        $this->assertSame(
            'src: ' . str_repeat('a', 995) . '...',
            OutputHelper::metadataText([['src' => str_repeat('a', 996)]], 'files')
        );
        $this->assertSame(
            'src: ' . str_repeat("\u{685C}", 995) . '...',
            OutputHelper::metadataText([['src' => str_repeat("\u{685C}", 2000)]], 'files')
        );
    }

    public function test_long_flat_map_is_not_shortened(): void
    {
        $pieces = array_fill(0, 20, str_repeat('a', 64));

        $this->assertSame(
            'type: ' . str_repeat('b', 2000) . ', description: ' . implode('', $pieces),
            OutputHelper::metadataText(['type' => str_repeat('b', 2000), 'description' => $pieces], 'details')
        );
    }

    /** @return string[] */
    private function elements(string $html): array
    {
        $document = new DOMDocument();
        $names = [];

        $document->loadHTML('<?xml encoding="utf-8"?><ul>' . $html . '</ul>', LIBXML_NOERROR);

        foreach ($document->getElementsByTagName('*') as $element) {
            $names[] = $element->nodeName;
        }

        return $names;
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_markup_in_metadata_adds_no_element(): void
    {
        $markup = '</b></p><img src=x onerror=alert(1)><script>alert(2)</script>"\'>';
        $html = $this->card([
            $markup => $markup,
            'files' => [[$markup => $markup, 'more' => [$markup => [$markup]]]],
        ]);

        $this->assertSame($this->elements($this->card(['a' => 'b', 'files' => 'c'])), $this->elements($html));
        $this->assertSame(6, substr_count($html, '&lt;script&gt;'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public function for_asset_name(): array
    {
        $piece = str_repeat('a', 64);
        $named = static function ($name): array {
            return ['asset' => ['packed_name' => 'Kermage', 'onchain_metadata' => ['name' => $name]]];
        };

        return [
            'in pieces' => [$named([$piece, 'b']), $piece . 'b'],
            'in words' => [$named(['The', 'Token']), 'The Token'],
            'map' => [$named(['en' => 'Token', 'de' => 'Marke']), 'en: Token, de: Marke'],
            'metadata name of zero' => [$named('0'), '0'],
            'asset named zero' => [['asset' => ['packed_name' => '0', 'onchain_metadata' => null]], '0'],
            'text of zero' => [['text' => '0'], '0'],
            'text of zero for a named asset' => [$named('Token') + ['text' => '0'], '0'],
            'empty text for a named asset' => [$named('Token') + ['text' => ''], 'Token'],
        ];
    }

    /**
     * @dataProvider for_asset_name
     * @param array<string, mixed> $variables
     */
    public function test_heading_shows_the_name(array $variables, string $expected): void
    {
        $this->assertSame(
            '<span class="text-2xl">' . $expected . '</span>',
            trim($this->render('asset-name', $variables))
        );
    }

    public function test_asset_without_a_name_has_no_heading(): void
    {
        $this->assertSame('', $this->render('asset-name', ['asset' => ['packed_name' => '']]));
        $this->assertSame('', $this->render('asset-name', ['asset' => ['onchain_metadata' => ['name' => '']]]));
        $this->assertSame('', $this->render('asset-name', ['asset' => ['onchain_metadata' => ['name' => []]]]));
    }
}
