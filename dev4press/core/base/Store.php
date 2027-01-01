<?php

namespace Dev4Press\v57\Core\Base;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Store {
	protected array $_data = array();

	public function __get( $name ) {
		return $this->_data[ $name ] ?? '';
	}

	public function __set( $name, $value ) {
		$this->_data[ $name ] = $value;
	}

	public function __clone() {
		foreach ( $this as $key => $val ) {
			if ( is_object( $val ) || ( is_array( $val ) ) ) {
				$this->{$key} = unserialize( serialize( $val ) );
			}
		}
	}

	public function init_data( $data ): void {
		$this->_data = $data;
	}

	public function to_array(): array {
		return $this->_data;
	}
}
