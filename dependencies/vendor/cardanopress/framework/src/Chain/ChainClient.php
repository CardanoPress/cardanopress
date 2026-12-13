<?php

/**
 * @package ThemePlate
 * @since   3.0.0
 */

namespace CardanoPress\Chain;

use CardanoPress\Clients\BaseClient;
use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Request;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response as BaseResponse;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use Exception;

/**
 * A Blockfrost API client for a chosen Chain Provider and Network. It is a BlockfrostClient,
 * so anything that takes one (AbstractBlockfrost::setClient()) takes it too.
 *
 * A request's own options override the client's: pass ['timeout' => 3, 'connect_timeout' => 3]
 * to request() for a short call; the defaults stay 10 seconds each.
 */
final class ChainClient extends BlockfrostClient
{
    private int $maxRetries;

    private function __construct(Endpoint $endpoint, string $apiKey, ?callable $handler, int $maxRetries)
    {
        $this->secrets = [$apiKey];
        $this->maxRetries = $maxRetries;

        $stacker = static function (HandlerStack $stack) use ($handler, $endpoint): void {
            if (null !== $handler) {
                $stack->setHandler($handler);
            }

            foreach ($endpoint->headers as $name => $value) {
                $stack->push(
                    Middleware::mapRequest(
                        static fn (RequestInterface $request) => $request->withHeader($name, $value)
                    ),
                    $name
                );
            }
        };

        BaseClient::__construct($endpoint->baseUri, $stacker);
    }

    /**
     * @param callable|null $handler    A Guzzle handler, such as a MockHandler in tests.
     * @param int           $maxRetries How often a 429, a 503 or a failed connection is retried; 0 never.
     */
    public static function blockfrost(
        Network $network,
        string $apiKey,
        ?callable $handler = null,
        int $maxRetries = self::MAX_RETRIES
    ): self {
        return new self((new BlockfrostProvider())->endpoint($network, $apiKey), $apiKey, $handler, $maxRetries);
    }

    /**
     * @param callable|null $handler    A Guzzle handler, such as a MockHandler in tests.
     * @param int           $maxRetries How often a 429, a 503 or a failed connection is retried; 0 never.
     */
    public static function demeter(
        Network $network,
        string $apiKey,
        ?callable $handler = null,
        int $maxRetries = self::MAX_RETRIES
    ): self {
        return new self((new DemeterProvider())->endpoint($network, $apiKey), $apiKey, $handler, $maxRetries);
    }

    public function retryDecider(
        int $retries,
        Request $request,
        ?BaseResponse $response = null,
        ?Exception $exception = null
    ): bool {
        if ($retries >= $this->maxRetries) {
            return false;
        }

        if ($exception instanceof ConnectException) {
            return true;
        }

        return null !== $response && in_array($response->getStatusCode(), self::RETRY_CODES, true);
    }
}
