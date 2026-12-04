<?php

/**
 * @package CardanoPress\Dependencies\ThemePlate
 */

namespace CardanoPress\Dependencies\ThemePlate\Core\Interfaces;

interface FieldsInterface {

	/**
	 * @param array<Field|mixed> $collection
	 * @return static
	 */
	public function fields( array $collection ): self;

}
