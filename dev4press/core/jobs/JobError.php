<?php

namespace Dev4Press\v57\Core\Jobs;

/** Stable machine code and public-safe message for an unsuccessful operation. */
final class JobError extends \RuntimeException {
	public function __construct( public readonly string $reason, string $message ) {
		parent::__construct( $message );
	}
}
