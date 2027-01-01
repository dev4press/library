<?php

namespace Dev4Press\v57\Core\Jobs;

/** Execution and retention settings captured when a run starts. */
final class Policy {
	public function __construct(
		public readonly int $slice_seconds = 20,
		public readonly int $save_reserve = 3,
		public readonly int $lease_seconds = 35,
		public readonly int $batch_size = 100,
		public readonly int $max_units = 500,
		public readonly int $max_retries = 3,
		public readonly int $retry_delay = 5,
		public readonly int $max_retry_delay = 300,
		public readonly int $max_yields = 5,
		public readonly int $max_crashes = 3,
		public readonly int $retain_runs = 3,
		public readonly bool $replay_safe = false
	) {
		if ( $slice_seconds < 1 || $slice_seconds > 120 || $save_reserve < 1 || $save_reserve > 30 ||
		     $lease_seconds < $slice_seconds + $save_reserve || $lease_seconds > 600 ||
		     $batch_size < 1 || $max_units < $batch_size || $max_units > 10000 ||
		     $max_retries < 0 || $max_retries > 10 || $retry_delay < 1 || $max_retry_delay < $retry_delay ||
		     $max_retry_delay > DAY_IN_SECONDS || $max_yields < 1 || $max_yields > 100 ||
		     $max_crashes < 1 || $max_crashes > 10 || $retain_runs < 1 || $retain_runs > 20 ) {
			throw new \InvalidArgumentException( 'Invalid job policy.' );
		}
	}
}
