<?php

namespace Dev4Press\v57\Service\Media\Pixabay;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Query {
	private string $_api_key;
	private string $_api_url = 'https://pixabay.com/api/';

	private array $_cache = array();

	public function __construct( $api_key ) {
		$this->_api_key = $api_key;
	}

	public static function instance( $api_key ) : Query {
		static $instance = false;

		if ( ! $instance ) {
			$instance = new Query( $api_key );
		}

		return $instance;
	}

	public function image( $id, $args = array() ) {
		$defaults = array(
			'lang' => 'en',
		);

		$args = wp_parse_args( $args, $defaults );

		$args['id']  = $id;
		$args['key'] = $this->_api_key;

		$url = add_query_arg( $args, $this->_api_url );

		$raw = wp_remote_get( $url );

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$body     = wp_remote_retrieve_body( $raw );
		$response = json_decode( $body );

		if ( isset( $response->hits[0] ) ) {
			return $this->_format_image( $response->hits[0] );
		}

		return new WP_Error( 'not_found', esc_html__( 'Specified image ID not found.', 'd4plib' ) );
	}

	public function images( $args = array() ) {
		$defaults = array(
			'q'              => '',
			'lang'           => '',
			'image_type'     => '',
			'orientation'    => '',
			'category'       => '',
			'min_width'      => '',
			'min_height'     => '',
			'colors'         => '',
			'safesearch'     => '',
			'editors_choice' => '',
			'order'          => '',
			'page'           => '',
			'per_page'       => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$args['key'] = $this->_api_key;

		$key = md5( 'images' . wp_json_encode( $args ) );

		if ( ! isset( $this->_cache[ $key ] ) ) {
			$args = array_filter( $args );
			$url  = add_query_arg( $args, $this->_api_url );

			$response = $this->_search_response( $url );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$out = array(
				'total'   => $response->totalHits,
				'results' => array(),
			);

			foreach ( $response->hits as $img ) {
				$out['results'][] = $this->_format_image( $img );
			}

			$this->_cache[ $key ] = (object) $out;
		}

		return $this->_cache[ $key ];
	}

	public function video( $id, $args = array() ) {
		$defaults = array(
			'lang' => 'en',
		);

		$args = wp_parse_args( $args, $defaults );

		$args['id']  = $id;
		$args['key'] = $this->_api_key;

		$url = add_query_arg( $args, $this->_api_url . 'videos/' );

		$raw = wp_remote_get( $url );

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$body     = wp_remote_retrieve_body( $raw );
		$response = json_decode( $body );

		if ( isset( $response->hits[0] ) ) {
			return $this->_format_video( $response->hits[0] );
		}

		return new WP_Error( 'not_found', __( 'Specified video ID not found.', 'd4plib' ) );
	}

	public function videos( $args = array() ) {
		$defaults = array(
			'q'              => '',
			'lang'           => '',
			'video_type'     => '',
			'category'       => '',
			'min_width'      => '',
			'min_height'     => '',
			'safesearch'     => '',
			'editors_choice' => '',
			'order'          => '',
			'page'           => '',
			'per_page'       => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$args['key'] = $this->_api_key;

		$key = md5( 'videos' . wp_json_encode( $args ) );

		if ( ! isset( $this->_cache[ $key ] ) ) {
			$args = array_filter( $args );
			$url  = add_query_arg( $args, $this->_api_url . 'videos/' );

			$response = $this->_search_response( $url );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$out = array(
				'total'   => $response->totalHits,
				'results' => array(),
			);

			foreach ( $response->hits as $img ) {
				$out['results'][] = $this->_format_video( $img );
			}

			$this->_cache[ $key ] = (object) $out;
		}

		return $this->_cache[ $key ];
	}

	private function _search_response( $url ) {
		$raw = wp_remote_get( $url );

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$status = (int) wp_remote_retrieve_response_code( $raw );

		if ( 200 !== $status ) {
			return new WP_Error(
				'pixabay_http_error',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Pixabay search returned HTTP status %d.', 'd4plib' ),
					$status
				)
			);
		}

		$response = json_decode( wp_remote_retrieve_body( $raw ) );

		if ( ! is_int( $response->totalHits ?? null ) || $response->totalHits < 0 || ! is_array( $response->hits ?? null ) ) {
			return new WP_Error( 'pixabay_invalid_response', __( 'Pixabay returned an invalid search response.', 'd4plib' ) );
		}

		return $response;
	}

	private function _format_image( $response ) : Image {
		return new Image( $response );
	}

	private function _format_video( $response ) : Video {
		return new Video( $response );
	}
}
