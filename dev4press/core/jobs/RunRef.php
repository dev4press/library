<?php

namespace Dev4Press\v57\Core\Jobs;

use InvalidArgumentException;

/**
 * Identifies one run by its WordPress site, registered job key, and run UUID.
 *
 * Use this value when linking to a run or issuing a command for it. A new run gets a new reference even if it
 * uses the same job key and arguments.
 */
final class RunRef {
	/**
	 * Build a reference to a specific run.
	 *
	 * @param int $site Owning WordPress site ID.
	 * @param string $key Exact registered job key.
	 * @param string $id Lowercase run UUID.
	 *
	 * @throws InvalidArgumentException If any part of the reference is malformed.
	 */
	public function __construct( public readonly int $site, public readonly string $key, public readonly string $id ) {
		if ( $site < 1 || ! self::valid_key( $key ) || ! preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id ) ) {
			throw new InvalidArgumentException( 'Invalid job run reference.' );
		}
	}

	/**
	 * Check the format of a job key before registration or lookup.
	 *
	 * @param string $key Candidate job key.
	 *
	 * @return bool Whether the key is at most 96 characters and uses valid slash-separated segments.
	 */
	public static function valid_key( string $key ): bool {
		return strlen( $key ) <= 96 && (bool) preg_match( '~^[a-z0-9][a-z0-9_-]*(?:/[a-z0-9][a-z0-9_-]*)+$~D', $key );
	}
}
