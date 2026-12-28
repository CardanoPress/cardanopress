<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress;

class Collection
{
    /** @var array<string, mixed> */
    private array $data;

    public const ASSETS_URL = 'https://ipfs.filebase.io/ipfs';
    private const LEGACY_ASSETS_URL = 'https://ipfs.blockfrost.dev/ipfs';
    /** Every gateway base a release has shipped as the default; add the old value when ASSETS_URL changes. */
    private const KNOWN_ASSETS_URLS = [
        self::LEGACY_ASSETS_URL,
        'https://ipfs.filebase.io/ipfs',
    ];
    public const ADA_HANDLE = [
        'mainnet' => 'f0ff48bbb7bbe9d59a40f1ce90e9e9d0ff5002ec48f232b49ca0fb9a',
        'testnet' => 'c21f8b778503fbcee295d6e633c125f70bcc16c897d8873163c6577e',
    ];

    /** @param array<string, mixed> $data */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * @param string[] $custom
     * @return string[]
     */
    public static function wantedPolicyIds(array $custom = []): array
    {
        $policyIds = Application::getInstance()->option('policy_ids');

        return array_filter(array_merge(
            array_values(self::ADA_HANDLE),
            array_column($policyIds, 'value'),
            array_filter($custom)
        ));
    }

    /** @return array<string, mixed> */
    public function filteredAsset(int $quantity = 0): array
    {
        $data = $this->data;

        if ($this->shouldSkip($data)) {
            return [];
        }

        $data['_quantity'] = $quantity;
        $data['packed_name'] = $data['asset_name'];

        if (is_string($data['packed_name']) && self::hasAssetLabel($data['packed_name'])) {
            $data['packed_name'] = substr($data['packed_name'], 8);
        }

        $data['packed_name'] = pack("H*", $data['packed_name']);
        $data['packed_name'] = trim($data['packed_name']);
        $data['packed_name'] = mb_convert_encoding($data['packed_name'], 'UTF-8');
        $data['parsed_image'] = '';

        if (isset($data['onchain_metadata']['image'])) {
            $link = $data['onchain_metadata']['image'];

            if (is_array($link)) {
                $link = implode('', $link);
            }

            $data['parsed_image'] = $this->getImageSrc($link);
        } elseif (isset($data['metadata']['logo'])) {
            $data['parsed_image'] = $this->getImageSrc($data['metadata']['logo'], true);
        }

        return apply_filters('cardanopress_collection_asset', $data, $quantity);
    }

    /**
     * Point a saved image link at the current gateway when it was built from a shipped default.
     *
     * Also repairs the links once saved for bare CIDs without the `/` after the legacy base.
     * Links under any other base are returned unchanged.
     */
    public static function rewriteStoredImage(string $image): string
    {
        foreach (self::KNOWN_ASSETS_URLS as $base) {
            if (str_starts_with($image, $base . '/')) {
                return self::ipfsGateway() . '/' . self::withoutIpfsPath(substr($image, strlen($base) + 1));
            }
        }

        $bareCid = '~\A' . preg_quote(self::LEGACY_ASSETS_URL, '~')
            . '(Qm[1-9A-HJ-NP-Za-km-z]{44}|baf[a-z2-7]{56,})([/?#].*)?\z~s';

        if (1 === preg_match($bareCid, $image, $matches)) {
            return self::ipfsGateway() . '/' . $matches[1] . ($matches[2] ?? '');
        }

        return $image;
    }

    /**
     * The gateway base whose image requests the front end spaces out: the shipped default, which is rate-limited,
     * or an empty string when the site uses a gateway of its own.
     */
    public static function pacedGateway(): string
    {
        return self::ASSETS_URL === self::ipfsGateway() ? self::ASSETS_URL : '';
    }

    public function grabHandle(): string
    {
        $data = $this->data;

        if (empty($data) || ! in_array($data['policy_id'], self::ADA_HANDLE, true)) {
            return '';
        }

        return $data['onchain_metadata']['name'] ?? '';
    }

    /** @param array<string, mixed> $data */
    private function shouldSkip(array $data): bool
    {
        if (empty($data)) {
            return true;
        }

        if (
            ! empty($data['onchain_metadata']) &&
            1 === count($data['onchain_metadata']) &&
            $data['policy_id'] === array_key_first($data['onchain_metadata'])
        ) {
            return true;
        }

        return false;
    }

    /**
     * Whether a hex asset name starts with a CIP-67 label: a zero nibble, the 16-bit label number,
     * its CRC-8 checksum (polynomial 0x07, initial value 0) and another zero nibble.
     */
    private static function hasAssetLabel(string $hexName): bool
    {
        if (1 !== preg_match('/\A0([0-9a-f]{4})([0-9a-f]{2})0/i', $hexName, $matches)) {
            return false;
        }

        $checksum = 0;

        foreach (str_split((string) hex2bin($matches[1])) as $byte) {
            $checksum ^= ord($byte);

            for ($bit = 0; $bit < 8; $bit++) {
                $checksum = ($checksum & 0x80) ? (($checksum << 1) ^ 0x07) & 0xFF : ($checksum << 1) & 0xFF;
            }
        }

        return hexdec($matches[2]) === $checksum;
    }

    private function getImageSrc(string $link, bool $base64 = false): string
    {
        if (str_starts_with($link, "https://")) {
            return $link;
        }

        if (str_starts_with($link, "ipfs://")) {
            $path = self::withoutIpfsPath(substr($link, strlen("ipfs://")));

            return '' === $path ? '' : self::ipfsGateway() . '/' . $path;
        }

        if (
            (str_starts_with($link, "Qm") && 46 === strlen($link)) ||
            (str_starts_with($link, "baf") && 59 === strlen($link))
        ) {
            return self::ipfsGateway() . '/' . $link;
        }

        if ($base64 && preg_match('/^([0-9a-zA-Z+\/]{4})*(([0-9a-zA-Z+\/]{2}==)|([0-9a-zA-Z+\/]{3}=))?$/', $link)) {
            return "data:image/png;base64," . $link;
        }

        if (str_starts_with($link, "data:image")) {
            return $link;
        }

        return '';
    }

    /** The filtered gateway base when it is valid, otherwise the shipped default. */
    private static function ipfsGateway(): string
    {
        $gateway = apply_filters('cardanopress_ipfs_gateway', self::ASSETS_URL);

        if (! is_string($gateway)) {
            return self::ASSETS_URL;
        }

        $gateway = rtrim(trim($gateway), '/');

        return self::isGatewayBase($gateway) ? $gateway : self::ASSETS_URL;
    }

    /**
     * Accepts only `http(s)://<host>[:port][/path]/ipfs` with a DNS name, IPv4 or bracketed IPv6 host,
     * a port of 1-65535, and no credentials, query, fragment or characters a URL must encode.
     *
     * Subdomain gateways (`<cid>.ipfs.<host>`) cannot be expressed as a base and are rejected.
     */
    private static function isGatewayBase(string $gateway): bool
    {
        if (1 === preg_match('/[^\x21-\x7E]|["<>\\\\^`{|}?#]/', $gateway)) {
            return false;
        }

        $parts = wp_parse_url($gateway);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = $parts['host'];
        $port = $parts['port'] ?? null;
        $path = $parts['path'] ?? '';

        if (1 === preg_match('/\A\[(.+)\]\z/', $host, $ipv6)) {
            $validHost = false !== filter_var($ipv6[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        } elseif (1 === preg_match('/(?:\A|\.)[0-9]+\z/', $host)) {
            // Browsers read a host ending in an all-numeric label as an IPv4 address.
            $validHost = false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        } else {
            $label = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?';
            $validHost = 1 === preg_match("/\A$label(?:\.$label)*\z/i", $host);
        }

        // The parser already fails on ports above 65535. Rebuilding from its parts rejects anything it read
        // differently, such as an empty port.
        $rebuilt = $parts['scheme'] . '://' . $host . (null === $port ? '' : ':' . $port) . $path;

        return in_array($parts['scheme'], ['http', 'https'], true)
            && $validHost
            && (null === $port || $port >= 1)
            && $rebuilt === $gateway
            && ('/ipfs' === $path || str_ends_with($path, '/ipfs'));
    }

    private static function withoutIpfsPath(string $path): string
    {
        return str_starts_with($path, 'ipfs/') ? substr($path, strlen('ipfs/')) : $path;
    }
}
