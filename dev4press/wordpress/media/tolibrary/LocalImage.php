<?php

namespace Dev4Press\v57\WordPress\Media\ToLibrary;

use Dev4Press\v57\WordPress\Media\ImageToMediaLibrary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LocalImage {
	use ImageToMediaLibrary;

	public function __construct( $path, $data = array(), $args = array() ) {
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
		$this->path = $path;

		if ( empty( $this->data['name'] ) ) {
			$this->data['name'] = basename( $this->path );

			$pos = strpos( $this->data['name'], '?' );
			if ( $pos > 0 ) {
				$this->data['name'] = substr( $this->data['name'], 0, $pos );
			}
		}

		$this->_prepare( $args );
	}

	public function upload( $post_parent = 0, $featured = false ) {
		$file = $this->_sideload( $this->path );

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$attachment_id = $this->_attach( $file, $post_parent );

		if ( ! is_wp_error( $attachment_id ) && $featured ) {
			set_post_thumbnail( $post_parent, $attachment_id );
		}

		return $attachment_id;
	}

	public static function run( $path, $data = array(), $post_parent = 0, $args = array() ) {
		$obj = new LocalImage( $path, $data, $args );

		return $obj->upload( $post_parent );
	}
}
