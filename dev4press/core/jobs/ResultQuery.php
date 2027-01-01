<?php

namespace Dev4Press\v57\Core\Jobs;

use InvalidArgumentException;

/**
 * Selects a directly addressable page within a run's named results collection.
 *
 * Pass this value with a RunRef to Jobs::results(). The first page is numbered zero.
 */
final class ResultQuery {
	/**
	 * Validate and select a result page.
	 *
	 * @param string $collection Lowercase collection name, starting with a letter.
	 * @param int $page Zero-based page index.
	 *
	 * @throws InvalidArgumentException If the name or page is invalid.
	 */
	public function __construct( public readonly string $collection, public readonly int $page = 0 ) {
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $collection ) || $page < 0 ) {
			throw new InvalidArgumentException( 'Invalid result page query.' );
		}
	}
}
