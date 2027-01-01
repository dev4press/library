<?php

namespace Dev4Press\v57\Core\Features;

use Dev4Press\v57\Core\Options\Element as EL;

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
 */
abstract class Admin {
	public string $name = '';

	protected function __construct() {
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

	public function get( $name, $default = null ) {
		return $this->f()->get_for_edit( $this->name, $name, $default );
	}

	public function settings( array $settings = array() ): array {
		return $settings;
	}

	public function el( string $name, string $title = '', string $notice = '', string $input = '' ): EL {
		return EL::f( $this->name . '__' . $name, $title, $notice, $input, $this->get( $name ) );
	}

	public function info( string $title = '', string $notice = '', array $more = array() ): EL {
		return EL::info( $title, $notice, $more );
	}
}
