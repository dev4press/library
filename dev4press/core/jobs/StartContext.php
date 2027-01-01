<?php

namespace Dev4Press\v57\Core\Jobs;

/** Arguments and identity captured for a single initialization call. */
final class StartContext {
	public function __construct( public readonly RunRef $run, public readonly array $args ) {
	}
}
