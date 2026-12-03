<?php
/**
 * Name:    Dev4Press\v57\Service\Media\Pexels\Query
 * Version: v5.7
 * Author:  Milan Petrovic
 * Email:   support@dev4press.com
 * Website: https://www.dev4press.com/
 *
 * @package Dev4PressLibrary
 *
 * == Copyright ==
 * Copyright 2008 - 2026 Milan Petrovic (email: support@dev4press.com)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>
 */

namespace Dev4Press\v57\Service\Media\Pexels;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Query {
	private string $_api_key;
	private string $_api_url = 'https://api.pexels.com/v1/';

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

	public function image( $id ) {
		$url = $this->_api_url . 'photos/' . $id;

		$raw = $this->_request( $url );

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$body     = wp_remote_retrieve_body( $raw );
		$response = json_decode( $body );

		return $this->_format_image( $response );
	}

	public function images( $args = array() ) {
		$defaults = array(
			'query'    => '',
			'page'     => 1,
			'per_page' => 15,
		);

		$args = wp_parse_args( $args, $defaults );

		$key = md5( 'images' . wp_json_encode( $args ) );

		if ( ! isset( $this->_cache[ $key ] ) ) {
			$url = add_query_arg( $args, $this->_api_url . 'search' );

			$response = $this->_search_response( $url, 'photos' );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$out = array(
				'page'     => $response->page,
				'per_page' => $response->per_page,
				'total'    => $response->total_results,
				'results'  => array(),
			);

			foreach ( $response->photos as $img ) {
				$out['results'][] = $this->_format_image( $img );
			}

			$this->_cache[ $key ] = (object) $out;
		}

		return $this->_cache[ $key ];
	}

	public function video( $id ) {
		$url = $this->_api_url . 'videos/videos/' . $id;

		$raw = $this->_request( $url );

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$body     = wp_remote_retrieve_body( $raw );
		$response = json_decode( $body );

		return $this->_format_video( $response );
	}

	public function videos( $args = array() ) {
		$defaults = array(
			'query'        => '',
			'page'         => 1,
			'per_page'     => 15,
			'min_width'    => '',
			'max_width'    => '',
			'min_duration' => '',
			'max_duration' => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$key = md5( 'videos' . wp_json_encode( $args ) );

		if ( ! isset( $this->_cache[ $key ] ) ) {
			$url = add_query_arg( $args, $this->_api_url . 'videos/search' );

			$response = $this->_search_response( $url, 'videos' );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$out = array(
				'page'     => $response->page,
				'per_page' => $response->per_page,
				'total'    => $response->total_results,
				'results'  => array(),
			);

			foreach ( $response->videos as $img ) {
				$out['results'][] = $this->_format_video( $img );
			}

			$this->_cache[ $key ] = (object) $out;
		}

		return $this->_cache[ $key ];
	}

	private function _search_response( $url, string $results_field ) {
		$raw = $this->_request( $url );

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$status = (int) wp_remote_retrieve_response_code( $raw );

		if ( 200 !== $status ) {
			return new WP_Error(
				'pexels_http_error',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Pexels search returned HTTP status %d.', 'd4plib' ),
					$status
				)
			);
		}

		$response = json_decode( wp_remote_retrieve_body( $raw ) );

		if ( ! is_int( $response->page ?? null ) ||
		     ! is_int( $response->per_page ?? null ) ||
		     ! is_int( $response->total_results ?? null ) ||
		     $response->total_results < 0 ||
		     ! is_array( $response->$results_field ?? null ) ) {
			return new WP_Error( 'pexels_invalid_response', __( 'Pexels returned an invalid search response.', 'd4plib' ) );
		}

		return $response;
	}

	private function _request( $url ) {
		$args = array(
			'timeout' => 15,
			'headers' => array(
				'Authorization' => $this->_api_key,
			),
		);

		return wp_remote_get( $url, $args );
	}

	private function _format_image( $response ) : Image {
		return new Image( $response );
	}

	private function _format_video( $response ) : Video {
		return new Video( $response );
	}
}
