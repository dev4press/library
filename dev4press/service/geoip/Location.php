<?php

namespace Dev4Press\v57\Service\GEOIP;

use Dev4Press\v57\Core\Helpers\Data;
use Dev4Press\v57\Core\Quick\Misc;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Location {
	public $status = 'invalid';

	public $ip = '';
	public $country_code = '';
	public $country_name = '';
	public $region_code = '';
	public $region_name = '';
	public $city = '';
	public $zip_code = '';
	public $time_zone = '';
	public $latitude = '';
	public $longitude = '';

	public $continent_code = '';

	public function __construct( $input ) {
		foreach ( (array) $input as $key => $value ) {
			if ( property_exists( $this, $key ) ) {
				$this->$key = $value;
			}
		}
	}

	public function location() : string {
		$location = '';

		if ( $this->status == 'active' && ! empty( $this->country_name ) ) {
			$location .= $this->country_name;

			if ( ! empty( $this->region_name ) ) {
				$location .= ', ' . $this->region_name;
			}

			if ( ! empty( $this->city ) ) {
				$location .= ', ' . $this->city;
			}

			if ( ! empty( $this->continent_code ) ) {
				$location .= ' (' . $this->continent() . ')';
			}
		}

		return $location;
	}

	public function flag( string $not_found = 'image' ) : string {
		return Misc::flag_from_country_code( $this->country_code, $this->location(), $this->status, $not_found );
	}

	public function serialize( string $format = 'json' ) {
		return $format == 'json' ? wp_json_encode( $this->data() ) : maybe_serialize( $this->data() );
	}

	public function data() : array {
		$data = (array) $this;

		return array_filter( $data );
	}

	public function meta() : array {
		$data = $this->data();

		foreach ( array( 'status', 'ip', 'country_code', 'country_name' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				unset( $data[ $key ] );
			}
		}

		return $data;
	}

	public function continent() {
		if ( empty( $this->continent_code ) ) {
			return '';
		}

		$list = Data::list_of_continents();

		return $list[ $this->continent_code ] ?? $this->continent_code;
	}
}
