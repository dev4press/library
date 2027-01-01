<?php

namespace Dev4Press\v57\Core\Jobs;

/**
 * Represents the public lifecycle and progress fields from a committed run revision.
 *
 * The run's phase identifies which callback is next or was last active. The state identifies its lifecycle,
 * such as running, retry_wait, or completed.
 */
final class RunStatus {
	/**
	 * Capture a public snapshot without the checkpoint or ownership token.
	 *
	 * @param RunRef $run Reference to the run represented by this snapshot.
	 * @param string $state Current lifecycle state.
	 * @param string $phase Work phase, initialize or process.
	 * @param int $revision Monotonically increasing committed snapshot revision.
	 * @param int $processed Number of units committed so far.
	 * @param int|null $total Known total, or null if unknown.
	 * @param string|null $accuracy Total accuracy, estimated or exact when the total is known.
	 * @param int $started_at Unix timestamp when the run was queued.
	 * @param int|null $last_progress_at Unix timestamp of the last committed progress or phase transition.
	 * @param int|null $heartbeat_at Unix timestamp of the last recorded claim or successful step.
	 * @param int|null $finished_at Unix timestamp of the terminal transition.
	 * @param int $slices Number of accepted slice claims.
	 * @param int $attempts Consecutive reported errors since meaningful progress.
	 * @param int|null $due_at Earliest Unix timestamp a pending delivery can be claimed.
	 * @param array{code: string, message: string, phase: string, attempt: int, checkpoint_revision: int}|null $error Recorded error details, if present.
	 * @param string|null $dispatch_error Stable transport diagnostic code, if a dispatch failed.
	 * @param string|null $notification_error Stable listener diagnostic code, if delivery failed.
	 */
	public function __construct(
		public readonly RunRef $run,
		public readonly string $state,
		public readonly string $phase,
		public readonly int $revision,
		public readonly int $processed,
		public readonly ?int $total,
		public readonly ?string $accuracy,
		public readonly int $started_at,
		public readonly ?int $last_progress_at,
		public readonly ?int $heartbeat_at,
		public readonly ?int $finished_at,
		public readonly int $slices,
		public readonly int $attempts,
		public readonly ?int $due_at,
		public readonly ?array $error,
		public readonly ?string $dispatch_error = null,
		public readonly ?string $notification_error = null
	) {
	}

	/**
	 * Determine whether the run reached a final outcome.
	 *
	 * @return bool Whether the state is completed, failed, or cancelled.
	 */
	public function terminal(): bool {
		return in_array( $this->state, array( 'completed', 'failed', 'cancelled' ), true );
	}
}
