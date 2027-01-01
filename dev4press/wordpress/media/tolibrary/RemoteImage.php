<?php

namespace Dev4Press\v57\WordPress\Media\ToLibrary;

use Dev4Press\v57\WordPress\Media\ImageToMediaLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteImage {
	use ImageToMediaLibrary;

	public function __construct( $url, $data = array(), $args = array() ) {
		$this->_init();

		$defaults = array(
			'name'        => '',
			'title'       => '',
			'slug'        => '',
			'caption'     => '',
			'alt'         => '',
			'description' => '',
		);

		$this->data = wp_parse_args( $data, $defaults );
		$this->url  = $url;

		if ( empty( $this->data['name'] ) ) {
			$this->data['name'] = basename( $this->url );

			$pos = strpos( $this->data['name'], '?' );
			if ( $pos > 0 ) {
				$this->data['name'] = substr( $this->data['name'], 0, $pos );
			}
		}

		$this->_prepare( $args );
	}

	public function download( $post_parent = 0, $featured = false ) {
		$temp = download_url( $this->url );

		if ( is_wp_error( $temp ) ) {
			return $temp;
		}

		$file = $this->_sideload( $temp );

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$attachment_id = $this->_attach( $file, $post_parent );

		if ( ! is_wp_error( $attachment_id ) && $featured ) {
			set_post_thumbnail( $post_parent, $attachment_id );
		}

		if ( file_exists( $temp ) ) {
			wp_delete_file( $temp );
		}

		return $attachment_id;
	}

	public static function run( $url, $data = array(), $post_parent = 0, $args = array() ) {
		$obj = new RemoteImage( $url, $data, $args );

		return $obj->download( $post_parent );
	}
}
