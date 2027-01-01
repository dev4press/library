<?php

namespace Dev4Press\v57\Core\Jobs;

use InvalidArgumentException;

/**
 * Defines the execution limits, retry behavior, and retention rules for a job.
 *
 * OptionStore persists these values when it creates a run. Later changes to a definition's defaults apply to new runs.
 */
final class Policy {
	/**
	 * Validate and capture the limits for one run.
	 *
	 * @param int $slice_seconds Maximum planned slice duration in seconds.
	 * @param int $save_reserve Seconds reserved for saving the slice outcome.
	 * @param int $lease_seconds Ownership duration in seconds, including the save reserve.
	 * @param int $batch_size Maximum number of units to fetch together.
	 * @param int $max_units Maximum number of units to process in one slice.
	 * @param int $max_retries Maximum consecutive retries for explicit temporary failures.
	 * @param int $retry_delay Initial backoff in seconds.
	 * @param int $max_retry_delay Maximum backoff in seconds, including jitter.
	 * @param int $max_yields Consecutive yields without progress at which the run fails.
	 * @param int $max_crashes Consecutive expired leases at which the run fails.
	 * @param int $retain_runs Number of recent terminal runs to keep, with the latest completion protected separately.
	 * @param bool $replay_safe Whether interrupted work can be attempted again after lease expiry.
	 * @param string $delivery Preferred delivery transport, cron or ajax.
	 * @param bool $notify_completion Whether to queue the durable terminal notification.
	 *
	 * @throws InvalidArgumentException If the settings are out of range or conflict.
	 */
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
		public readonly bool $replay_safe = false,
		public readonly string $delivery = 'cron',
		public readonly bool $notify_completion = false
	) {
		if ( $slice_seconds < 1 || $slice_seconds > 120 ) {
			throw new InvalidArgumentException( 'The slice duration must be between 1 and 120 seconds.' );
		}

		if ( $save_reserve < 1 || $save_reserve > 30 ) {
			throw new InvalidArgumentException( 'The save reserve must be between 1 and 30 seconds.' );
		}

		$minimum_lease = $slice_seconds + $save_reserve;

		if ( $lease_seconds < $minimum_lease || $lease_seconds > 600 ) {
			throw new InvalidArgumentException( 'The lease must cover the slice and save reserve and be at most 600 seconds.' );
		}

		if ( $batch_size < 1 ) {
			throw new InvalidArgumentException( 'The batch size must be positive.' );
		}

		if ( $max_units < $batch_size || $max_units > 10000 ) {
			throw new InvalidArgumentException( 'The unit limit must cover one batch and be at most 10,000.' );
		}

		if ( $max_retries < 0 || $max_retries > 10 ) {
			throw new InvalidArgumentException( 'The retry limit must be between 0 and 10.' );
		}

		if ( $retry_delay < 1 ) {
			throw new InvalidArgumentException( 'The initial retry delay must be at least one second.' );
		}

		if ( $max_retry_delay < $retry_delay || $max_retry_delay > DAY_IN_SECONDS ) {
			throw new InvalidArgumentException( 'The maximum retry delay must cover the initial delay and be at most one day.' );
		}

		if ( $max_yields < 1 || $max_yields > 100 ) {
			throw new InvalidArgumentException( 'The yield limit must be between 1 and 100.' );
		}

		if ( $max_crashes < 1 || $max_crashes > 10 ) {
			throw new InvalidArgumentException( 'The expired lease limit must be between 1 and 10.' );
		}

		if ( $retain_runs < 1 || $retain_runs > 20 ) {
			throw new InvalidArgumentException( 'The number of retained runs must be between 1 and 20.' );
		}

		if ( ! in_array( $delivery, array( 'cron', 'ajax' ), true ) ) {
			throw new InvalidArgumentException( 'Job delivery must use Cron or Ajax.' );
		}
	}
}
