<?php

namespace Dev4Press\v57\Service\GEOIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GEOJSIO extends Locator {
	private $_location_convert = array(
		'ip'             => 'ip',
		'continent_code' => 'continent_code',
		'country_code'   => 'country_code',
		'country'        => 'country_name',
		'region'         => 'region_name',
		'city'           => 'city',
		'latitude'       => 'latitude',
		'longitude'      => 'longitude',
		'timezone'       => 'time_zone',
	);

	protected $_multi_ip_call = true;
	protected $_url = 'https://get.geojs.io/v1/ip/geo.json?ip=';

	protected function url( $ips ) : string {
		$ips = (array) $ips;

		return $this->_url . join( ',', $ips );
	}

	protected function process( $raw ) : ?Location {
		$code = array(
			'status' => 'active',
		);

		foreach ( $raw as $key => $value ) {
			if ( isset( $this->_location_convert[ $key ] ) ) {
				$code[ $this->_location_convert[ $key ] ] = $value;
			}
		}

		return new Location( $code );
	}
}
