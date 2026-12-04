<?php

/**
 * @package ThemePlate
 */

namespace CardanoPress\Foundation;

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\Psr\Log\LoggerInterface;
use CardanoPress\Interfaces\BlockfrostInterface;
use CardanoPress\SharedBase;
use CardanoPress\Traits\Loggable;

abstract class AbstractBlockfrost extends SharedBase implements BlockfrostInterface
{
    use Loggable;

    protected BlockfrostClient $client;
    /**
     * @var array{}|array{
     *     status_code: int,
     *     data: mixed[],
     *     error?: string|mixed[],
     * }
     */
    protected array $lastResponse = [];

    /** @var array<string, string> */
    protected static array $projectIds = [
        'mainnet' => '',
        'testnet' => '',
    ];

    public function __construct(string $queryNetwork, ?LoggerInterface $logger = null)
    {
        $projectId = $this->getProjectId($queryNetwork);
        $this->client = new BlockfrostClient($projectId);

        if (null !== $logger) {
            $this->setLogger($logger);
        }

        $this->initialize(); // Set logger here
    }

    public static function useProjectIds(string $mainnet, string $testnet): void
    {
        self::$projectIds['mainnet'] = $mainnet;
        self::$projectIds['testnet'] = $testnet;
    }

    public static function getProjectId(string $network): string
    {
        return self::$projectIds[$network] ?? '';
    }

    public static function isReady(string $network): bool
    {
        return '' !== self::getProjectId($network);
    }

    public function setClient(BlockfrostClient $client): void
    {
        $this->client = $client;
    }

    public function getClient(): BlockfrostClient
    {
        return $this->client;
    }

    public function request(string $endpoint, array $query = []): array
    {
        $response = $this->client->request('GET', $endpoint, compact('query'));
        $this->lastResponse = $response;

        if (200 !== $response['status_code'] || ! empty($response['error'])) {
            $this->log($this->maskProjectIds($endpoint));
            $this->log($this->maskProjectIds(print_r($query, true)));
            $this->log($this->maskProjectIds(print_r($response, true)));
        }

        return $response;
    }

    /** The client masks only its own errors; the logged endpoint and query come from callers. */
    private function maskProjectIds(string $text): string
    {
        $projectIds = array_filter(static::$projectIds, static fn (string $projectId): bool => '' !== $projectId);

        return str_replace($projectIds, '[redacted]', $text);
    }

    /** @return mixed */
    public function getResponse(?string $key = null)
    {
        if (null === $key) {
            return $this->lastResponse;
        }

        return $this->lastResponse[$key] ?? null;
    }
}
