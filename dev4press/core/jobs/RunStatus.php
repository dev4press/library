<?php

namespace Dev4Press\v57\Core\Jobs;

/** Display-safe snapshot of one committed run revision. */
final class RunStatus {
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
		public readonly ?array $error
	) {
	}

	public function terminal() : bool {
		return in_array( $this->state, array( 'completed', 'failed', 'cancelled' ), true );
	}
}
