<?php

/**
 * @package ThemePlate
 * @since   3.0.0
 */

namespace CardanoPress\Chain;

/**
 * Where one Chain Provider answers for one Network, and the headers that carry the API Key.
 *
 * @internal
 */
final readonly class Endpoint
{
    /**
     * @param array<string, string> $headers Header name => value.
     */
    public function __construct(
        public string $baseUri,
        public array $headers,
    ) {
    }
}
