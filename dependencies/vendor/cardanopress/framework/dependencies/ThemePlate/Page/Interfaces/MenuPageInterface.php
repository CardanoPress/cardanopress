<?php

/**
 * Setup options page
 *
 * @package CardanoPress\Dependencies\ThemePlate
 * @since 0.1.0
 */

namespace CardanoPress\Dependencies\ThemePlate\Page\Interfaces;

/** `config()` also accepts `icon_url`. */
interface MenuPageInterface {

	public function icon( string $url ): self;

}
