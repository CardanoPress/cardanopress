<?php

/**
 * Setup a field type
 *
 * @package CardanoPress\Dependencies\ThemePlate
 * @since 0.1.0
 */

namespace CardanoPress\Dependencies\ThemePlate\Core\Field;

use CardanoPress\Dependencies\ThemePlate\Core\Field;
use CardanoPress\Dependencies\ThemePlate\Core\Helper\MainHelper;

class RadioField extends Field {

	public function render( $value ): void {

		$options = $this->get_options();
		$seq     = MainHelper::is_sequential( $options );
		$tag     = 'radiolist' === $this->get_config( 'type' ) ? 'p' : 'span';

		if ( ! empty( $options ) ) {
			echo '<fieldset id="' . esc_attr( $this->get_config( 'id' ) ) . '">';

			foreach ( $options as $option_value => $option_label ) {
				$option_value = ( $seq ? (int) $option_value + 1 : $option_value );

				echo '<' . esc_attr( $tag ) . '>';
				echo '<label><input
						type="radio"
						name="' . esc_attr( $this->get_config( 'name' ) ) . '"
						value="' . esc_attr( (string) $option_value ) . '"
						' . checked( $value, $option_value, false ) .
						$this->required_attr() . // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						' />' . esc_html( $option_label ) . '</label>';
				echo '</' . esc_attr( $tag ) . '>';
			}

			echo '</fieldset>';
		}

	}

}
