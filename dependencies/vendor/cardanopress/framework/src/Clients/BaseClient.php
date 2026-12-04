<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace CardanoPress\Clients;

use CardanoPress\Dependencies\GuzzleHttp\Client as GuzzleClient;
use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\GuzzleException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\RequestException;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Request;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response as BaseResponse;
use CardanoPress\Dependencies\Psr\Http\Message\ResponseInterface;
use DateTime;
use Exception;
use JsonException;

/**
 * @phpstan-type Response array{
 *     status_code: int,
 *     data: mixed[],
 *     error?: string|mixed[],
 * }
 */
class BaseClient
{
    private GuzzleClient $client;

    /** @var Response */
    protected array $lastResponse = [
        'status_code' => 0,
        'data' => [],
    ];

    /**
     * Values masked in the errors this client returns, so they never reach the logs.
     *
     * @var string[]
     */
    protected array $secrets = [];

    public const RETRY_CODES = [429, 503];
    public const MAX_RETRIES = 5;
    private const MAX_DELAY = 3000;

    /**
     * @param string $baseUri
     * @param (callable(HandlerStack): void)|null $stacker
     */
    public function __construct(string $baseUri, ?callable $stacker = null)
    {
        $this->client = new GuzzleClient([
            'base_uri' => $baseUri,
            'timeout' => 10,
            'connect_timeout' => 10,
            'handler' => $this->createHandler($stacker),
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * @param (callable(HandlerStack): void)|null $stacker
     *
     * @return HandlerStack
     */
    private function createHandler(?callable $stacker = null): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::retry([$this, 'retryDecider'], [$this, 'retryDelay']));

        if (null !== $stacker) {
            $stacker($stack);
        }

        return $stack;
    }

    public function retryDecider(
        int $retries,
        Request $request,
        ?BaseResponse $response = null,
        ?Exception $exception = null
    ): bool {
        if ($retries >= static::MAX_RETRIES) {
            return false;
        }

        if ($exception instanceof ConnectException) {
            return true;
        }

        if (null !== $response && in_array($response->getStatusCode(), static::RETRY_CODES, true)) {
            return true;
        }

        return false;
    }

    public function retryDelay(int $numberOfRetries, ?ResponseInterface $response = null): int
    {
        if (null === $response || ! $response->hasHeader('Retry-After')) {
            return (int) min(1000 * 2 ** ($numberOfRetries - 1), self::MAX_DELAY);
        }

        $retryAfter = $response->getHeaderLine('Retry-After');

        if (! is_numeric($retryAfter)) {
            try {
                $retryAfter = (new DateTime($retryAfter))->getTimestamp() - time();
            } catch (Exception $e) {
                $retryAfter = 0;
            }
        }

        return (int) max(0, min((int) $retryAfter * 1000, self::MAX_DELAY));
    }

    /**
     * Make a request to the API endpoint
     *
     * @param  string                $method
     * @param  string                $endpoint
     * @param  array<string, mixed>  $options
     *
     * @return Response
     */
    public function request(string $method, string $endpoint, array $options = []): array
    {
        $failed = [
            'status_code' => 500,
            'data' => [],
        ];

        try {
            $value = $this->parseResponse($this->client->request($method, $endpoint, $options));
        } catch (RequestException $error) {
            $response = $error->getResponse();
            $value = null === $response
                ? $failed + ['error' => $error->getMessage()]
                : $this->parseResponse($response);
        } catch (GuzzleException $error) {
            $value = $failed + ['error' => $error->getMessage()];
        }

        $value = $this->redact($value);
        $this->lastResponse = $value;

        return $value;
    }

    /**
     * A success must carry a JSON object or array; an error keeps its HTTP status
     * and, without a usable JSON body, gets a message naming that status.
     *
     * @return Response
     */
    private function parseResponse(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $summary = trim('HTTP ' . $status . ' ' . $response->getReasonPhrase());

        try {
            $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $data = null;
        }

        if ($status >= 400) {
            return [
                'status_code' => $status,
                'data' => [],
                'error' => is_array($data) && [] !== $data ? $data : $summary,
            ];
        }

        if (! is_array($data)) {
            return [
                'status_code' => 502,
                'data' => [],
                'error' => 'Invalid response body, expected a JSON object or array: ' . $summary,
            ];
        }

        return [
            'status_code' => $status,
            'data' => $data,
        ];
    }

    /**
     * @param  Response $response
     *
     * @return Response
     */
    protected function redact(array $response): array
    {
        $secrets = array_filter($this->secrets, static fn (string $secret): bool => '' !== $secret);

        if ([] === $secrets || ! isset($response['error'])) {
            return $response;
        }

        $response['error'] = is_string($response['error'])
            ? str_replace($secrets, '[redacted]', $response['error'])
            : self::mask($response['error'], $secrets);

        return $response;
    }

    /**
     * @param  mixed[]  $values
     * @param  string[] $secrets
     *
     * @return mixed[]
     */
    private static function mask(array $values, array $secrets): array
    {
        $masked = [];

        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $key = str_replace($secrets, '[redacted]', $key);
            }

            if (is_string($value)) {
                $value = str_replace($secrets, '[redacted]', $value);
            } elseif (is_array($value)) {
                $value = self::mask($value, $secrets);
            }

            $masked[$key] = $value;
        }

        return $masked;
    }

    /**
     * @return Response
     */
    public function getLastResponse(): array
    {
        return $this->lastResponse;
    }
}
