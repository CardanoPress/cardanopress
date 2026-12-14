<?php

/**
 * @package ThemePlate
 * @since   3.0.0
 */

namespace CardanoPress\Chain;

/**
 * The Cardano chain a query targets. Testnet is not a Network: it is the wallet's side, which
 * the site resolves to its configured Network, preprod or preview.
 */
enum Network: string
{
    case Mainnet = 'mainnet';
    case Preprod = 'preprod';
    case Preview = 'preview';
}
