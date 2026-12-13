<?php

/**
 * @package ThemePlate
 */

namespace Tests;

use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use PBWebDev\CardanoPress\ChainSettings;

/**
 * Keeps the Chain Provider clients off the network. OfflineHttp sees only WordPress HTTP, while the
 * clients send through Guzzle, so every client the settings build answers here unless a test hands
 * them a handler of its own; such a test registers this again when it ends.
 */
class OfflineChain
{
    public static function register(): void
    {
        ChainSettings::useHandler([self::class, 'reject']);
    }

    /**
     * Reports through _doing_it_wrong(), like OfflineHttp, and answers with a status no client retries.
     *
     * @param array<string, mixed> $options
     */
    public static function reject(RequestInterface $request, array $options): PromiseInterface
    {
        $message = sprintf('Unmocked Chain Provider request to %s', $request->getUri());

        _doing_it_wrong(__METHOD__, $message, '');

        return Create::promiseFor(new Response(500, [], (string) json_encode(['message' => $message])));
    }
}
