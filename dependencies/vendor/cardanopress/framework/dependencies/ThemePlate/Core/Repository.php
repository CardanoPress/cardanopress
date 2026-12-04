<?php

/**
 * @package CardanoPress\Dependencies\ThemePlate
 */

namespace CardanoPress\Dependencies\ThemePlate\Core;

class Repository {

	protected Handler $handler;
	/**
	 * @var Field[] $items
	 */
	protected array $items = array();
	/**
	 * @var Field[] $misses
	 */
	protected array $misses = array();


	public function __construct( Handler $handler ) {

		$this->handler = $handler;

	}


	public function store( Config $config ): void {

		$this->items += $config->get_fields();

	}


	public function search( string $key ): Field {

		return $this->items[ $key ] ?? $this->misses[ $key ] ?? $this->field( $key );

	}


	/**
	 * @return mixed
	 */
	public function retrieve( string $key, string $current_id ) {

		$field = $this->search( $key );

		return $this->handler->get_value( $field, '', $current_id );

	}


	protected function field( string $key ): Field {

		$field = new class( $key ) extends Field {
			/**
			 * @param mixed $value
			 */
			public function render( $value ): void {}
		};

		$this->misses[ $key ] = $field;

		return $field;

	}


	/**
	 * @return Field[]
	 */
	public function dump(): array {

		return $this->items;

	}

}
