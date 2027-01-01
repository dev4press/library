<?php

namespace Dev4Press\v57\Core\Jobs;

/** Changes produced by one unit of initialization or processing. */
final class Step {
	private function __construct(
		public readonly string $kind,
		public readonly array $checkpoint = array(),
		public readonly int $processed_delta = 0,
		public readonly array $changes = array(),
		public readonly ?JobError $error = null
	) {
		if ( $processed_delta < 0 ) {
			throw new \InvalidArgumentException( 'Processed units cannot decrease.' );
		}
	}

	/** Commit progress and continue with another delivery. */
	public static function advance( array $checkpoint, int $processed_delta = 0, array $changes = array() ) : self {
		return new self( 'advance', $checkpoint, $processed_delta, $changes );
	}

	/** Commit progress and publish a completed outcome. */
	public static function complete( array $checkpoint, int $processed_delta = 0, array $changes = array() ) : self {
		return new self( 'complete', $checkpoint, $processed_delta, $changes );
	}

	public static function retry( JobError $error ) : self {
		return new self( 'retry', error: $error );
	}

	public static function fail( JobError $error ) : self {
		return new self( 'fail', error: $error );
	}
}
