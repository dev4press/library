<?php

namespace Dev4Press\v57\Core\Features;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @method bool is_active()
 * @method bool is_enabled()
 * @method bool is_early()
 * @method bool is_always_on()
 * @method bool has_settings()
 * @method bool has_menu()
 * @method bool has_meta_tab()
 * @method string get_scope()
 * @property string $feature_name
 */
abstract class Item {
	public string $name = '';
	public array $settings = array();

	protected function __construct() {
		if ( $this->has_settings() ) {
			$this->settings = $this->f()->get_settings( $this->name );
		}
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

	abstract public function f();

	public function __call( $name, $arguments ) {
		return $this->f()->attribute( $name, $this->name );
	}

	public function __get( $name ) {
		return $name == 'feature_name' ? $this->name : ( $this->settings[ $name ] ?? '' );
	}

	public function get( $name, $default = '' ) {
		return $this->settings[ $name ] ?? $default;
	}

	public function has( $name ): bool {
		return isset( $this->settings[ $name ] );
	}
}
