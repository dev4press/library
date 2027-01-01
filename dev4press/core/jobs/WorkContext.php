<?php

namespace Dev4Press\v57\Core\Jobs;

use Closure;

/**
 * Supplies Definition::process() with the committed inputs and a cooperative interruption check.
 *
 * Read the checkpoint to resume work and the summary to calculate updated metrics. Stage updates in the returned Step.
 */
final class WorkContext {
	/**
	 * Provide the state and interruption check for a single processing call.
	 *
	 * @param RunRef $run The run being processed.
	 * @param array<string, mixed> $args Normalized arguments captured at start.
	 * @param array<string, mixed>|object $checkpoint Hydrated resume fields.
	 * @param array<string, mixed>|object $summary Hydrated summary fields.
	 * @param Closure(): bool $yield Callback that tells the definition when to stop starting new work.
	 * @param int $batch_size Maximum number of units to fetch together.
	 * @param int $max_units Maximum number of units to process in one slice.
	 * @param (Closure(): ?string)|null $reason Callback supplying the current yield reason.
	 */
	public function __construct(
		public readonly RunRef $run,
		public readonly array $args,
		private readonly array|object $checkpoint,
		private readonly array|object $summary,
		private readonly Closure $yield,
		public readonly int $batch_size = 100,
		public readonly int $max_units = 500,
		private readonly ?Closure $reason = null
	) {
	}

	/**
	 * Read the resume state from the last committed step.
	 *
	 * @return array<string, mixed>|object The hydrated checkpoint.
	 */
	public function checkpoint(): array|object {
		return $this->checkpoint;
	}

	/**
	 * Read the summary from the last committed step.
	 *
	 * @return array<string, mixed>|object The hydrated summary.
	 */
	public function summary(): array|object {
		return $this->summary;
	}

	/**
	 * Ask whether to stop before starting another unit of work.
	 *
	 * @return bool Whether the slice should return its current outcome.
	 */
	public function should_yield(): bool {
		return ( $this->yield )();
	}

	/**
	 * Explain why the slice should stop before starting another unit.
	 *
	 * @return string|null A yield reason or null while the slice can continue.
	 */
	public function yield_reason(): ?string {
		return $this->reason === null ? ( $this->should_yield() ? 'requested' : null ) : ( $this->reason )();
	}
}
