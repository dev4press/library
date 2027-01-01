<?php

namespace Dev4Press\v57\Core\Quick;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BP {
	/**
	 * Checks if a BuddyPress plugin is active and meets the minimum required version.
	 *
	 * @param string $min_version Minimum version of the BuddyPress plugin required (default is '7.0').
	 *
	 * @return bool True if the plugin is active and meets the minimum version, false otherwise.
	 */
	public static function is_active( string $min_version = '7.0' ): bool {
		if ( WPR::is_plugin_active( 'buddypress/bp-loader.php' ) && function_exists( 'bp_get_version' ) ) {
			return version_compare( bp_get_version(), $min_version, '>=' );
		} else {
			return false;
		}
	}
}
