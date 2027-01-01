<?php

namespace Dev4Press\v57\Core\Jobs;

use RuntimeException;

/**
 * Carries a stable machine-readable reason and a public-safe message for a job error.
 *
 * Public operations can throw this exception. Definitions can pass it to Step::retry() or Step::fail() to
 * record a work outcome.
 */
final class JobError extends RuntimeException {
	/**
	 * Build an error for a caller or a persisted run outcome.
	 *
	 * @param string $reason Stable machine-readable reason, such as stale_claim.
	 * @param string $message Public-safe human-readable message.
	 */
	public function __construct( public readonly string $reason, string $message ) {
		parent::__construct( $message );
	}
}
