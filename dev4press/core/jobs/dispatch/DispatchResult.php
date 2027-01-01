<?php

namespace Dev4Press\v57\Core\Jobs\Dispatch;

/**
 * Reports whether a transport accepted a wake-up for a run.
 *
 * A transport acknowledgment is independent of the worker claiming the run.
 *
 * @internal
 */
final class DispatchResult {
	/**
	 * Record transport acceptance or a public-safe delivery diagnostic.
	 *
	 * @param string|null $error Stable failure code, or null when accepted.
	 */
	public function __construct( public readonly ?string $error = null ) {
	}
}
