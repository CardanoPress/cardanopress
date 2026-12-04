<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress;

use CardanoPress\Foundation\AbstractProfile;

class Profile extends AbstractProfile
{
    private string $prefix = 'cardanopress_';

    protected function initialize(): void
    {
    }

    /** @return mixed[] */
    public function storedAssets(): array
    {
        return array_map(static function ($asset) {
            if (is_array($asset) && isset($asset['parsed_image']) && is_string($asset['parsed_image'])) {
                $asset['parsed_image'] = Collection::rewriteStoredImage($asset['parsed_image']);
            }

            return $asset;
        }, parent::storedAssets());
    }

    /** @return string[] */
    public function storedHandles(): array
    {
        $saved = $this->getMeta($this->prefix . 'stored_handles', true);

        return array_filter((array)$saved);
    }

    /** @param string[] $data */
    public function saveHandles(array $data): bool
    {
        return (bool)$this->updateMeta($this->prefix . 'stored_handles', $data);
    }

    public function getFavoriteHandle(): string
    {
        $saved = $this->getMeta($this->prefix . 'favorite_handle', true);

        return $saved ?? '';
    }

    public function getTrimmedAddress(): string
    {
        $trimmedAddress = str_replace(['addr1', 'addr_test1'], ['', ''], $this->connectedWallet());

        return substr($trimmedAddress, 0, 2) . '...' . substr($trimmedAddress, -4);
    }

    public function saveFavoriteHandle(string $handle): bool
    {
        return (bool)$this->updateMeta($this->prefix . 'favorite_handle', $handle);
    }

    /** @return array<string, mixed> */
    public function getAccountInfo(): array
    {
        $saved = $this->getMeta($this->prefix . 'account_info', true);

        return (array)$saved ?: [];
    }

    /** @param array<string, mixed> $data */
    public function saveAccountInfo(array $data): bool
    {
        return (bool)$this->updateMeta($this->prefix . 'account_info', $data);
    }

    public function dismissNotice(string $type, bool $reset = false): bool
    {
        return (bool)$this->updateMeta($this->prefix . 'dismissed_' . $type, ! $reset);
    }

    public function isDismissedNotice(string $type): bool
    {
        return (bool)$this->getMeta($this->prefix . 'dismissed_' . $type, true);
    }
}
