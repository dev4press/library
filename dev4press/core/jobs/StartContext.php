<?php

namespace Dev4Press\v57\Core\Jobs;

/**
 * Gives Definition::initialize() the identity and effective inputs of the queued run.
 *
 * Use these captured arguments to establish the initial checkpoint or to complete an empty workload.
 */
final class StartContext {
	/**
	 * Supply the persisted start inputs to an initialization call.
	 *
	 * @param RunRef $run Reference to the run being initialized.
	 * @param array<string, mixed> $args Normalized arguments captured at start.
	 */
	public function __construct( public readonly RunRef $run, public readonly array $args ) {
	}
}
