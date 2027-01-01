<?php

namespace Dev4Press\v57\Core\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Core {
	public string $store = 'd4plib';

	public function __construct() {
		$this->clear();
	}

	/** @deprecated 5.5.0 Use self::i() instead. To be removed in 5.7.0. */
	public static function instance(): static {
		return static::i();
	}

	public static function i(): static {
		static $instance = array();

		if ( ! isset( $instance[ static::class ] ) ) {
			$instance[ static::class ] = new static();
		}

		return $instance[ static::class ];
	}

	private function _key( $group, $key ): string {
		return $group . '::' . $key;
	}

	public function store(): Store {
		return Store::i();
	}

	public function add( $group, $key, $data ): bool {
		return $this->store()->add( $this->_key( $group, $key ), $data, $this->store );
	}

	public function set( $group, $key, $data ): bool {
		return $this->store()->set( $this->_key( $group, $key ), $data, $this->store );
	}

	public function get( $group, $key, $default = false ) {
		$obj = $this->store()->get( $this->_key( $group, $key ), $this->store );

		return $obj === false ? $default : $obj;
	}

	public function delete( $group, $key ): bool {
		return $this->store()->delete( $this->_key( $group, $key ), $this->store );
	}

	public function in( $group, $key ): bool {
		return $this->store()->in( $this->_key( $group, $key ), $this->store );
	}

	public function clear(): void {
		$this->store()->flush( $this->store );
	}

	public function storage(): array {
		return $this->store()->get_group( $this->store );
	}
}
