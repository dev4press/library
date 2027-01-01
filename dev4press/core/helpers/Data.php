<?php

namespace Dev4Press\v57\Core\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Data {
	/**
	 * Retrieves a list of continents with their corresponding codes.
	 *
	 * @return array An associative array of continents.
	 */
	public static function list_of_continents(): array {
		return array(
			'AF' => __( 'Africa', 'd4plib' ),
			'AS' => __( 'Asia', 'd4plib' ),
			'EU' => __( 'Europe', 'd4plib' ),
			'NA' => __( 'North America', 'd4plib' ),
			'SA' => __( 'South America', 'd4plib' ),
			'OC' => __( 'Oceania', 'd4plib' ),
			'AN' => __( 'Antarctica', 'd4plib' ),
		);
	}
}
