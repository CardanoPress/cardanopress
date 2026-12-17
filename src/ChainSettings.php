<?php

/**
 * @package ThemePlate
 * @since   2.0.0
 */

namespace PBWebDev\CardanoPress;

use CardanoPress\Chain\ChainClient;
use CardanoPress\Chain\Network;
use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\RequestException;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Promise\Create;
use CardanoPress\Dependencies\GuzzleHttp\Promise\PromiseInterface;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\GuzzleHttp\Utils;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;

/**
 * The site's Chain Provider settings as saved: the Chain Provider, the Network the wallets' testnet side
 * reads, and the API Key of each side. Upgraded sites keep what their Blockfrost Project IDs imply, with
 * nothing migrated.
 *
 * It reads the option directly, so it works before the settings page registers its fields, and it never
 * throws. The framework's chain classes need PHP 8.2, so below it nothing is ready and they never load.
 */
final class ChainSettings
{
    public const PROVIDERS = ['blockfrost', 'demeter'];
    public const TESTNETS = ['preprod', 'preview'];

    /** The Networks a Blockfrost Project ID can name with its prefix; testnet is retired. */
    private const PROJECT_ID_NETWORKS = ['mainnet', 'preprod', 'preview', 'testnet'];

    /** @var callable|null */
    private static $handler = null;

    /** Whether a read in this PHP request ended in a failed connection; never stored. */
    private static bool $unreachable = false;

    /** @var array<string, mixed> */
    private array $option;

    /** @var array<string, string> Blockfrost Project IDs set for this request through Blockfrost::useProjectIds(). */
    private array $projectIds;

    /**
     * @param array<string, mixed>  $option
     * @param array<string, string> $projectIds
     */
    private function __construct(array $option, array $projectIds)
    {
        $this->option = $option;
        $this->projectIds = $projectIds;
    }

    /** The saved settings, with the Blockfrost Project IDs set for this request. */
    public static function current(): self
    {
        $option = get_option(Admin::OPTION_KEY, []);

        return new self(is_array($option) ? $option : [], Blockfrost::projectIdOverrides());
    }

    /**
     * Settings as given, such as the value a save is about to store.
     *
     * @param mixed $value Anything other than an array reads as empty.
     */
    public static function fromOption($value): self
    {
        return new self(is_array($value) ? $value : [], []);
    }

    /**
     * Lets tests, and manual checks against stubbed Chain Providers, answer every request a client built
     * here sends, unless the caller passes a handler of its own. Lifts a stop after a failed connection.
     *
     * @internal
     */
    public static function useHandler(?callable $handler): void
    {
        self::$handler = $handler;
        self::$unreachable = false;
    }

    /**
     * A saved choice wins. Unset, a site with a Blockfrost Project ID keeps Blockfrost, as does a site
     * given Project IDs for this request with no Demeter API Key saved; any other site uses Demeter.
     */
    public function provider(): string
    {
        $saved = $this->option['chain_provider'] ?? '';

        if (in_array($saved, self::PROVIDERS, true)) {
            return $saved;
        }

        if ([] !== array_filter($this->savedKeys('blockfrost_project_id'))) {
            return 'blockfrost';
        }

        if ([] !== array_filter($this->projectIds) && [] === array_filter($this->savedKeys('demeter_api_key'))) {
            return 'blockfrost';
        }

        return 'demeter';
    }

    /**
     * The side a wallet network reads: mainnet or testnet. A preprod or preview network, which wallets
     * connected before 1.36.5 can have saved, reads the testnet side only while it is the chosen testnet
     * Network; anything else reads no side, never mainnet.
     */
    public function side(string $network): string
    {
        if ('mainnet' === $network || 'testnet' === $network) {
            return $network;
        }

        if (in_array($network, self::TESTNETS, true) && $network === $this->testnet()) {
            return 'testnet';
        }

        return '';
    }

    /** The Network a wallet network queries: mainnet, preprod or preview, or empty when there is none. */
    public function network(string $network): string
    {
        $side = $this->side($network);

        return 'testnet' === $side ? $this->testnet() : $side;
    }

    /** The API Key a wallet network's queries use, or empty when that network is not ready. */
    public function apiKey(string $network): string
    {
        $target = $this->network($network);

        if ('' === $target || ! self::supported()) {
            return '';
        }

        if ('demeter' === $this->provider()) {
            return $this->savedKeys('demeter_api_key')[$target] ?? '';
        }

        $projectId = $this->projectId($this->side($network));
        $prefix = substr($projectId, 0, 7);

        // A Project ID that names another Network never queries this one in its place.
        if (in_array($prefix, self::PROJECT_ID_NETWORKS, true) && $prefix !== $target) {
            return '';
        }

        return $projectId;
    }

    public function isReady(string $network): bool
    {
        return '' !== $this->apiKey($network);
    }

    public function hasAnyReadySide(): bool
    {
        return $this->isReady('mainnet') || $this->isReady('testnet');
    }

    /**
     * The testnet Networks with a saved Demeter API Key.
     *
     * @return string[]
     */
    public function demeterTestnets(): array
    {
        $keys = array_filter($this->savedKeys('demeter_api_key'));

        return array_values(array_intersect(self::TESTNETS, array_keys($keys)));
    }

    /** Whether both would query the same Chain Provider and Networks with the same API Keys. */
    public function sameChainAs(self $other): bool
    {
        if ($this->provider() !== $other->provider()) {
            return false;
        }

        foreach (['mainnet', 'testnet'] as $side) {
            if ($this->network($side) !== $other->network($side) || $this->apiKey($side) !== $other->apiKey($side)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The client for a wallet network. On a network that is not ready, it answers every request itself
     * with a 401, and nothing reaches any Chain Provider.
     *
     * @param callable|null $handler    A Guzzle handler, in place of the one useHandler() set.
     * @param int|null      $maxRetries How often a 429 or a 503 is retried; a failed connection, once at most.
     */
    public function client(string $network, ?callable $handler = null, ?int $maxRetries = null): BlockfrostClient
    {
        return self::keyClient(
            $this->provider(),
            $this->network($network),
            $this->apiKey($network),
            $maxRetries ?? BlockfrostClient::MAX_RETRIES,
            $handler
        );
    }

    /**
     * The client for one API Key on one Network, whatever the settings say, such as a key being checked.
     *
     * @param callable|null $handler A Guzzle handler, in place of the one useHandler() set.
     */
    public static function keyClient(
        string $provider,
        string $network,
        string $apiKey,
        int $maxRetries,
        ?callable $handler = null
    ): BlockfrostClient {
        $chain = self::supported() ? Network::tryFrom($network) : null;

        if (null === $chain || '' === $apiKey || ! in_array($provider, self::PROVIDERS, true)) {
            return self::unconfigured();
        }

        $handler = self::stopAfterFailedConnection($handler ?? self::$handler ?? Utils::chooseHandler(), $maxRetries);

        if ('demeter' === $provider) {
            return ChainClient::demeter($chain, $apiKey, $handler, $maxRetries);
        }

        return ChainClient::blockfrost($chain, $apiKey, $handler, $maxRetries);
    }

    /**
     * Retries a try that fails to connect only once. When a read ends in a failed connection, every client
     * built here rejects each later request of this PHP request without sending it, so an unreachable Chain
     * Provider costs at most two tries and one wait per request rather than every read's retries.
     */
    private static function stopAfterFailedConnection(callable $handler, int $maxRetries): callable
    {
        // The failed connections of the read in progress; a client sends one read at a time.
        $failures = 0;

        return static function (RequestInterface $request, array $options) use ($handler, $maxRetries, &$failures) {
            if (self::$unreachable) {
                return Create::rejectionFor(
                    new RequestException('The Chain Provider could not be reached earlier in this request', $request)
                );
            }

            $retries = (int) ($options['retries'] ?? 0);

            if (0 === $retries) {
                $failures = 0;
            }

            return $handler($request, $options)->then(
                null,
                static function ($reason) use ($request, $retries, $maxRetries, &$failures) {
                    if (! $reason instanceof ConnectException) {
                        return Create::rejectionFor($reason);
                    }

                    $failures++;

                    if (1 === $failures && $retries < $maxRetries) {
                        return Create::rejectionFor($reason);
                    }

                    self::$unreachable = true;

                    // Any other exception ends the read here: the client retries only a ConnectException.
                    return Create::rejectionFor(new RequestException($reason->getMessage(), $request, null, $reason));
                }
            );
        };
    }

    private static function supported(): bool
    {
        // A PHP 7.4 site can still load this class, while PHPStan analyses for PHP 8.2 and up.
        return PHP_VERSION_ID >= 80200; // @phpstan-ignore greaterOrEqual.alwaysTrue
    }

    private static function unconfigured(): BlockfrostClient
    {
        $answer = static function (): PromiseInterface {
            $body = [
                'status_code' => 401,
                'error' => 'Unauthorized',
                'message' => 'No API Key for this Network',
            ];

            return Create::promiseFor(new Response(401, [], (string) json_encode($body)));
        };

        return new BlockfrostClient('', HandlerStack::create($answer));
    }

    /**
     * The saved testnet Network; else, on Demeter, the Network of the single saved Demeter testnet API Key;
     * else the one the saved Blockfrost testnet Project ID names. Two Demeter testnet keys are never guessed
     * between.
     */
    private function testnet(): string
    {
        $saved = $this->option['chain_testnet'] ?? '';

        if (in_array($saved, self::TESTNETS, true)) {
            return $saved;
        }

        $demeterTestnets = 'demeter' === $this->provider() ? $this->demeterTestnets() : [];

        if (1 === count($demeterTestnets)) {
            return $demeterTestnets[0];
        }

        $prefix = substr($this->projectId('testnet'), 0, 7);

        return in_array($prefix, self::TESTNETS, true) ? $prefix : '';
    }

    /** The Blockfrost Project ID for a side; one set for this request wins on a Blockfrost site. */
    private function projectId(string $side): string
    {
        $override = $this->projectIds[$side] ?? '';

        if ('' !== $override && 'blockfrost' === $this->provider()) {
            return $override;
        }

        return $this->savedKeys('blockfrost_project_id')[$side] ?? '';
    }

    /**
     * A saved group of API Keys, keeping only the string values.
     *
     * @return array<string, string>
     */
    private function savedKeys(string $key): array
    {
        $keys = $this->option[$key] ?? [];

        return is_array($keys) ? array_filter($keys, 'is_string') : [];
    }
}
