<?php

/**
 * @package ThemePlate
 * @since   1.36.2
 */

namespace PBWebDev\CardanoPress\Helpers;

class OutputHelper
{
    private const ALLOWED_IMAGE_MIMES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
    ];
    private const MAX_METADATA_LEVELS = 5;
    private const MAX_METADATA_LENGTH = 1000;

    public static function escapeSrc(string $value): string
    {
        if ('' === $value) {
            return '';
        }

        if (! str_starts_with($value, 'data:')) {
            return esc_url($value);
        }

        if (1 !== preg_match('#^data:(image/[a-z]+)[;,]#', $value, $matches)) {
            return '';
        }

        if (! in_array($matches[1], self::ALLOWED_IMAGE_MIMES, true)) {
            return '';
        }

        return esc_attr($value);
    }

    /**
     * The first visible character of a name, with its accents or emoji parts, or `?` when it has none.
     *
     * Returns plain text: escape it on output.
     */
    public static function initial(string $name): string
    {
        // Skips spaces, control and format characters, and accents without a letter.
        return 1 === preg_match('/(?![\p{Z}\p{Cc}\p{Cf}\p{M}])\X/u', $name, $matches) ? $matches[0] : '?';
    }

    /**
     * An on-chain metadata value as one line of text.
     *
     * A value that holds other lists or maps is shortened to a fixed depth and length, other values never are.
     *
     * Returns plain text: escape it on output.
     *
     * @param mixed $value
     * @param string $key The name of the entry, which tells one text or address in pieces from a list.
     */
    public static function metadataText($value, string $key = ''): string
    {
        if (! is_array($value)) {
            return self::plainText($value);
        }

        $text = self::piecesText($value, $key) ?? self::listText($value, 1);

        if (mb_strlen($text, 'UTF-8') <= self::MAX_METADATA_LENGTH || ! self::isNested($value)) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_METADATA_LENGTH, 'UTF-8') . '...';
    }

    /** @param mixed $value */
    private static function plainText($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * One text or address that was split to fit the size of an on-chain string, or null for any other value.
     *
     * @param mixed[] $value
     */
    private static function piecesText(array $value, string $key): ?string
    {
        $isAddress = in_array($key, ['src', 'image', 'logo'], true);

        if (! $isAddress && ! in_array($key, ['name', 'description'], true)) {
            return null;
        }

        if ([] === $value || ! array_is_list($value) || $value !== array_filter($value, 'is_string')) {
            return null;
        }

        if ($isAddress) {
            // Not any word with a colon: a piece of an inline drawing can start with `fill:` or `xmlns:`.
            $scheme = '~\A(?:[a-z][a-z0-9+.-]*://|(?:https?|ipfs|ar|data):)~i';
            $hasSeveralAddresses = [] !== preg_grep($scheme, array_slice($value, 1));

            return $hasSeveralAddresses ? null : implode('', $value);
        }

        foreach (array_slice($value, 0, -1) as $piece) {
            // A string holds 64 bytes, and a cut before a longer character leaves up to three of them unused.
            if (strlen($piece) < 61 || strlen($piece) > 64) {
                return implode(' ', array_diff($value, ['']));
            }
        }

        return implode('', $value);
    }

    /** @param mixed[] $value */
    private static function listText(array $value, int $level): string
    {
        if ($level > self::MAX_METADATA_LEVELS) {
            return [] === $value ? '' : '...';
        }

        $isList = array_is_list($value);
        $isOuterList = 1 === $level && $isList && self::isNested($value);
        $parts = [];

        foreach ($value as $name => $item) {
            if (! is_array($item)) {
                $text = self::plainText($item);
            } else {
                $text = self::piecesText($item, (string) $name);

                if (null === $text) {
                    $text = self::listText($item, $level + 1);
                    $text = '' === $text || $isOuterList ? $text : '(' . $text . ')';
                }

                if ('' === $text) {
                    continue;
                }
            }

            $parts[] = $isList ? $text : $name . ': ' . $text;
        }

        if ($level > 1 && '' === implode('', $parts)) {
            return '';
        }

        return implode($isOuterList ? '; ' : ', ', $parts);
    }

    /**
     * Whether a value holds other lists or maps. A text or address in pieces is not one.
     *
     * @param mixed[] $value
     */
    private static function isNested(array $value): bool
    {
        foreach ($value as $name => $item) {
            if (is_array($item) && null === self::piecesText($item, (string) $name)) {
                return true;
            }
        }

        return false;
    }
}
