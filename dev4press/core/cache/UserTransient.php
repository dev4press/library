<?php

namespace Dev4Press\v57\Core\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UserTransient {
	protected function __construct() {
	}

	/** @deprecated 5.5.0 Use self::i() instead. To be removed in 5.7.0. */
	public static function instance(): static {
		return static::i();
	}

	public static function i(): static {
		static $instance = null;

		if ( ! isset( $instance ) ) {
			$instance = new static();
		}

		return $instance;
	}

	public function delete( $user_id, $transient ): void {
		$transient_option  = '_transient_' . $transient;
		$transient_timeout = '_transient_timeout_' . $transient;

		delete_user_meta( $user_id, $transient_option );
		delete_user_meta( $user_id, $transient_timeout );
	}

	public function get( $user_id, $transient ) {
		$transient_option  = '_transient_' . $transient;
		$transient_timeout = '_transient_timeout_' . $transient;

		if ( get_user_meta( $user_id, $transient_timeout, true ) < time() ) {
			delete_user_meta( $user_id, $transient_option );
			delete_user_meta( $user_id, $transient_timeout );

			return false;
		}

		return get_user_meta( $user_id, $transient_option, true );
	}

	public function set( $user_id, $transient, $value, $expiration = 86400 ): void {
		$transient_option  = '_transient_' . $transient;
		$transient_timeout = '_transient_timeout_' . $transient;

		if ( get_user_meta( $user_id, $transient_option, true ) != '' ) {
			delete_user_meta( $user_id, $transient_option );
			delete_user_meta( $user_id, $transient_timeout );
		}

		add_user_meta( $user_id, $transient_timeout, time() + $expiration, true );
		add_user_meta( $user_id, $transient_option, $value, true );
	}
}
