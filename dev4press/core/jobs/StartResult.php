<?php

namespace Dev4Press\v57\Core\Jobs;

/** Reference and effective arguments returned by a start request. */
final class StartResult {
	public function __construct( public readonly RunRef $run, public readonly array $args, public readonly bool $created ) {
	}
}
