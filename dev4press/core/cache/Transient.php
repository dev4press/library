<?php

namespace Dev4Press\v57\Core\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Transient {
	public string $store = 'd4plib';

	protected $expiration = DAY_IN_SECONDS;
	protected array $elements = array();

	protected function __construct() {
	}

	public static function i(): static {
		static $instance = array();

		if ( ! isset( $instance[ static::class ] ) ) {
			$instance[ static::class ] = new static();
		}

		return $instance[ static::class ];
	}

	protected function _key( $name, $args = array() ): string {
		$key = $name;

		if ( ! empty( $args ) ) {
			$key .= '-' . md5( wp_json_encode( $args ) );
		}

		return $this->store . '-' . $key;
	}

	protected function expiration( $name ) {
		return $this->elements[ $name ]['expiration'] ?? $this->expiration;
	}

	public function get( string $name, array $args = array(), bool $force_current = false ) {
		$key   = $this->_key( $name, $args );
		$value = $force_current ? false : get_transient( $key );

		if ( ! $value ) {
			$value = $this->call( $name, $args );

			set_transient( $key, $value, $this->expiration( $name ) );
		}

		return $value;
	}

	abstract protected function call( $name, $args = array() ): array;
}
