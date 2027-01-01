<?php

namespace Dev4Press\v57\Core\Jobs;

/** Select a zero-based storage page in a result collection. */
final class ResultQuery {
	public function __construct( public readonly string $collection, public readonly int $page = 0 ) {
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $collection ) || $page < 0 ) {
			throw new \InvalidArgumentException( 'Invalid result page query.' );
		}
	}
}
