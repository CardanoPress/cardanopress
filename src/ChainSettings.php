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
 * The site's Chain Provider settings as saved: the Network the wallets' testnet side reads, and the
 * Demeter API Key of each side. Demeter is the only Chain Provider.
 *
 * It reads the option directly, so it works before the settings page registers its fields, and it never
 * throws. The framework's chain classes need PHP 8.2, so below it nothing is ready and they never load.
 */
final class ChainSettings
{
    public const PROVIDERS = ['demeter'];
    public const TESTNETS = ['preprod', 'preview'];

    /** @var callable|null */
    private static $handler = null;

    /** Whether a read in this PHP request ended in a failed connection; never stored. */
    private static bool $unreachable = false;

    /** @var array<string, mixed> */
    private array $option;

    /** @param array<string, mixed> $option */
    private function __construct(array $option)
    {
        $this->option = $option;
    }

    public static function current(): self
    {
        return self::fromOption(get_option(Admin::OPTION_KEY, []));
    }

    /**
     * Settings as given, such as the value a save is about to store.
     *
     * @param mixed $value Anything other than an array reads as empty.
     */
    public static function fromOption($value): self
    {
        return new self(is_array($value) ? $value : []);
    }

    /**
     * The settings with the Blockfrost Project IDs deleted and a Chain Provider of Blockfrost cleared, or
     * null when they hold neither. Where the testnet Project ID's prefix still decides the testnet Network,
     * that Network is stored first, so the site reads the same Network afterwards.
     *
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    public static function withoutBlockfrost($value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $onBlockfrost = 'blockfrost' === ($value['chain_provider'] ?? '');

        if (! $onBlockfrost && ! array_key_exists('blockfrost_project_id', $value)) {
            return null;
        }

        $settings = new self($value);
        $saved = $value['chain_testnet'] ?? '';

        // With one Demeter testnet API Key, that key's Network decides already.
        if (! in_array($saved, self::TESTNETS, true) && 1 !== count($settings->demeterTestnets())) {
            $network = $settings->testnet();

            if ('' !== $network) {
                $value['chain_testnet'] = $network;
            }
        }

        unset($value['blockfrost_project_id']);

        if ($onBlockfrost) {
            unset($value['chain_provider']);
        }

        return $value;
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

    /** Every site reads through Demeter, whatever Chain Provider it saved before 2.1.0. */
    public function provider(): string
    {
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

        return $this->savedKeys('demeter_api_key')[$target] ?? '';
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

    /** Whether both would query the same Networks with the same API Keys. */
    public function sameChainAs(self $other): bool
    {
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

        return ChainClient::demeter($chain, $apiKey, $handler, $maxRetries);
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
     * The saved testnet Network; else the Network of the single saved Demeter testnet API Key; else, until
     * the upgrade deletes them, the one the saved Blockfrost testnet Project ID names. Two Demeter testnet
     * keys are never guessed between.
     */
    private function testnet(): string
    {
        $saved = $this->option['chain_testnet'] ?? '';

        if (in_array($saved, self::TESTNETS, true)) {
            return $saved;
        }

        $demeterTestnets = $this->demeterTestnets();

        if (1 === count($demeterTestnets)) {
            return $demeterTestnets[0];
        }

        $prefix = substr($this->savedKeys('blockfrost_project_id')['testnet'] ?? '', 0, 7);

        return in_array($prefix, self::TESTNETS, true) ? $prefix : '';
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
