<?php

namespace Dev4Press\v57\Service\GEOIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GEOPlugin extends Locator {
	private $_location_convert = array(
		'ip'            => 'ip',
		'countryCode'   => 'country_code',
		'countryName'   => 'country_name',
		'regionCode'    => 'region_code',
		'regionName'    => 'region_name',
		'city'          => 'city',
		'latitude'      => 'latitude',
		'longitude'     => 'longitude',
		'continentCode' => 'continent_code',
	);

	protected $_url = 'http://www.geoplugin.net/json.gp?ip=';

	protected function url( $ips ) : string {
		return $this->_url . $ips;
	}

	protected function process( $raw ) : ?Location {
		$code = array(
			'status' => 'active',
		);

		foreach ( $raw as $key => $value ) {
			$ck = substr( $key, 10 );

			if ( isset( $this->_location_convert[ $ck ] ) ) {
				$code[ $this->_location_convert[ $ck ] ] = $value;
			}
		}

		return new Location( $code );
	}
}
