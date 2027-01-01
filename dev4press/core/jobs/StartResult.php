<?php

namespace Dev4Press\v57\Core\Jobs;

/**
 * Tells a start caller which run to follow and which arguments it is using.
 *
 * When a start returns an already active run, the response carries that run's original arguments and reports
 * created as false.
 */
final class StartResult {
	/**
	 * Describe the outcome of a start request.
	 *
	 * @param RunRef $run The newly created or already active run.
	 * @param array<string, mixed> $args Effective arguments associated with that run.
	 * @param bool $created Whether this request created the run.
	 */
	public function __construct( public readonly RunRef $run, public readonly array $args, public readonly bool $created ) {
	}
}
