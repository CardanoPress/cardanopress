<?php

/**
 * @package ThemePlate
 * @since   3.0.0
 */

namespace CardanoPress\Chain;

/**
 * Demeter's Blockfrost-compatible API. Its keys name no Network: the key, not the host,
 * decides which Network a request reads, so the host only has to match the site's choice.
 *
 * @internal
 */
final class DemeterProvider implements Provider
{
    public function endpoint(Network $network, string $apiKey): Endpoint
    {
        return new Endpoint(
            'https://cardano-' . $network->value . '.blockfrost-m1.dmtr.host/api/v0/',
            ['dmtr-api-key' => $apiKey]
        );
    }
}
