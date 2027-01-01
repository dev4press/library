<?php

namespace Dev4Press\v57\Core\Helpers;

use Dev4Press\v57\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Source {
	private array $paths = array();
	private array $origins = array();

	private function __construct() {
		foreach (
			array(
				'plugin'      => WP_PLUGIN_DIR,
				'mu-plugin'   => WPMU_PLUGIN_DIR,
				'stylesheet'  => get_stylesheet_directory(),
				'template'    => get_template_directory(),
				'uploads'     => WordPress::i()->uploads_directory(),
				'wp-content'  => WP_CONTENT_DIR,
				'wp-includes' => ABSPATH . 'wp-includes',
				'wp-admin'    => ABSPATH . 'wp-admin',
				'wp-core'     => ABSPATH,
				'unknown'     => null,
			) as $key => $path
		) {
			if ( is_null( $path ) ) {
				continue;
			}

			$this->paths[ $key ] = wp_normalize_path( $path );
		}
	}

	/** @deprecated 5.5.0 Use self::i() instead. */
	public static function instance(): self {
		return static::i();
	}

	public static function i(): self {
		static $instance = false;

		if ( $instance === false ) {
			$instance = new Source();
		}

		return $instance;
	}

	public function origin( string $file, $strip_abspath = true ): array {
		$file = wp_normalize_path( $file );

		if ( isset( $this->origins[ $file ] ) ) {
			return $this->origins[ $file ];
		}

		$scope = '';
		$value = '';

		foreach ( $this->paths as $scope => $dir ) {
			if ( $dir && ( str_starts_with( $file, trailingslashit( $dir ) ) ) ) {
				break;
			}
		}

		switch ( $scope ) {
			case 'plugin':
			case 'mu-plugin':
				$plugin = plugin_basename( $file );

				if ( strpos( $plugin, '/' ) ) {
					$plugin = explode( '/', $plugin );
					$plugin = reset( $plugin );
				} else {
					$plugin = basename( $plugin );
				}

				$plugin = sanitize_file_name( $plugin );
				$value  = strtolower( $plugin );
				break;
			case 'stylesheet':
				$value = get_stylesheet();
				break;
			case 'template':
				$value = get_template();
				break;
		}

		$input = $file;

		if ( $strip_abspath ) {
			$abspath = wp_normalize_path( ABSPATH );

			if ( str_starts_with( $file, $abspath ) ) {
				$input = '/' . substr( $file, strlen( $abspath ) );
			}
		}

		$result = array(
			'file'  => $input,
			'scope' => empty( $scope ) ? 'unknown' : $scope,
		);

		if ( ! empty( $value ) ) {
			$result['value'] = $value;
		}

		$this->origins[ $file ] = $result;

		return $this->origins[ $file ];
	}
}
