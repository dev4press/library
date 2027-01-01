<?php

namespace Dev4Press\v57\Core\Quick;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Request {
	/**
	 * Determines if the current request method is POST.
	 *
	 * @return bool True if the request method is POST, false otherwise.
	 */
	public static function is_post(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && $_SERVER['REQUEST_METHOD'] === 'POST';
	}

	/**
	 * Checks if the current HTTP request method is GET.
	 *
	 * @return bool True if the request method is GET, otherwise false.
	 */
	public static function is_get(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && $_SERVER['REQUEST_METHOD'] === 'GET';
	}

	/**
	 * Checks if a specified key exists in the given request scope.
	 *
	 * @param string $key The key to check for existence.
	 * @param string $scope The request scope to check within. Defaults to 'REQUEST'.
	 *                      Possible values are 'REQUEST', 'POST', or 'GET'.
	 *
	 * @return bool True if the key exists in the specified scope, otherwise false.
	 */
	public static function has_key( $key, $scope = 'REQUEST' ): bool {
		switch ( $scope ) {
			default:
			case 'REQUEST':
				return isset( $_REQUEST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification
			case 'POST':
				return isset( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification
			case 'GET':
				return isset( $_GET[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}
}
