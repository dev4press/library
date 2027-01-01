<?php

namespace Dev4Press\v57\Service\Media\Pexels;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Image {
	public $id;
	public $url;
	public $name;
	public $slug;
	public $extension;

	public $width;
	public $height;

	public $images;

	public $photographer;

	public function __construct( $response ) {
		$this->id  = $response->id;
		$this->url = $response->url;

		$this->width  = $response->width;
		$this->height = $response->height;

		$this->photographer = (object) array(
			'id'   => $response->photographer_id,
			'name' => $response->photographer,
			'url'  => $response->photographer_url,
		);

		$this->images = $response->src;

		preg_match( '/pexels\.com\/photo\/(.+?)-\d+?\//', $this->url, $output );

		if ( ! empty( $output ) && isset( $output[1] ) ) {
			$this->slug = $output[1];
			$this->name = str_replace( '-', ' ', $output[1] );
			$this->name = ucfirst( $this->name );
		}

		$this->extension = pathinfo( $this->images->original, PATHINFO_EXTENSION );
	}

	public function custom( $width, $height ) {
		$url = $this->images->original;

		$url = add_query_arg( 'auto', 'compress', $url );
		$url = add_query_arg( 'cs', 'tinysrgb', $url );
		$url = add_query_arg( 'fit', 'crop', $url );
		$url = add_query_arg( 'h', absint( $height ), $url );

		return add_query_arg( 'w', absint( $width ), $url );
	}
}
