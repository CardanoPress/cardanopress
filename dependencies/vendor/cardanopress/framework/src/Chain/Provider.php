<?php

/**
 * @package ThemePlate
 * @since   3.0.0
 */

namespace CardanoPress\Chain;

/**
 * A Chain Provider that serves the Blockfrost API: data, not a client of its own.
 *
 * @internal
 */
interface Provider
{
    public function endpoint(Network $network, string $apiKey): Endpoint;
}
