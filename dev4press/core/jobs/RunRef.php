<?php

namespace Dev4Press\v57\Core\Jobs;

/** Identifies a run on its owning WordPress site. */
final class RunRef {
	public function __construct( public readonly int $site, public readonly string $key, public readonly string $id ) {
		if ( $site < 1 || ! self::valid_key( $key ) || ! preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id ) ) {
			throw new \InvalidArgumentException( 'Invalid job run reference.' );
		}
	}

	public static function valid_key( string $key ) : bool {
		return strlen( $key ) <= 96 && (bool) preg_match( '~^[a-z0-9][a-z0-9_-]*(?:/[a-z0-9][a-z0-9_-]*)+$~D', $key );
	}
}
