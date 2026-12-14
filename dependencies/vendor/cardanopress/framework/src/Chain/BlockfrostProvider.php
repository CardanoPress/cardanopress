<?php

/**
 * @package ThemePlate
 * @since   3.0.0
 */

namespace CardanoPress\Chain;

use CardanoPress\Clients\BlockfrostClient;

/**
 * @internal
 */
final class BlockfrostProvider implements Provider
{
    public function endpoint(Network $network, string $apiKey): Endpoint
    {
        return new Endpoint(BlockfrostClient::ENDPOINT[$network->value], ['project_id' => $apiKey]);
    }
}
