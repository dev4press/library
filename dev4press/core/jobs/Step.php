<?php

namespace Dev4Press\v57\Core\Jobs;

use InvalidArgumentException;

/**
 * Proposes the outcome of one call to Definition::initialize() or Definition::process().
 *
 * Create a step through a named factory. When the caller still owns the slice, OptionStore commits its accepted
 * progress, summary, findings, and activity together.
 */
final class Step {
	/**
	 * Build the immutable value used by the named factories.
	 *
	 * @param string $kind Outcome identifier used by the store.
	 * @param array<string, mixed> $checkpoint Fields from which to resume work.
	 * @param int $processed_delta Newly processed units to add on commit.
	 * @param array<string, mixed> $changes Optional progress, summary, result, activity, or delivery fields.
	 * @param JobError|null $error Error for a retry or permanent failure.
	 *
	 * @throws InvalidArgumentException If the processed delta is negative.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly array $checkpoint = array(),
		public readonly int $processed_delta = 0,
		public readonly array $changes = array(),
		public readonly ?JobError $error = null
	) {
		if ( $processed_delta < 0 ) {
			throw new InvalidArgumentException( 'Processed units cannot decrease.' );
		}
	}

	/**
	 * Propose a checkpoint and another delivery for this run.
	 *
	 * @param array<string, mixed> $checkpoint Fields from which the next slice should resume.
	 * @param int $processed_delta Number of newly completed units.
	 * @param array<string, mixed> $changes Optional total and accuracy, summary, results, activity, yield_reason, or due_at.
	 *
	 * @return self A step that leaves the run queued when progress is accepted.
	 * @throws InvalidArgumentException If the processed delta is negative.
	 */
	public static function advance( array $checkpoint, int $processed_delta = 0, array $changes = array() ): self {
		return new self( 'advance', $checkpoint, $processed_delta, $changes );
	}

	/**
	 * Propose the final checkpoint and transition to completed.
	 *
	 * @param array<string, mixed> $checkpoint Final resume fields to retain with the run.
	 * @param int $processed_delta Number of newly completed units.
	 * @param array<string, mixed> $changes Optional final total and accuracy, summary, results, and activity.
	 *
	 * @return self A step that completes the run when accepted.
	 * @throws InvalidArgumentException If the processed delta is negative.
	 */
	public static function complete( array $checkpoint, int $processed_delta = 0, array $changes = array() ): self {
		return new self( 'complete', $checkpoint, $processed_delta, $changes );
	}

	/**
	 * Report a temporary failure and let the store apply the captured retry policy.
	 *
	 * @param JobError $error Machine-readable reason and public-safe message.
	 *
	 * @return self A step that preserves the committed checkpoint and retries if allowance remains.
	 */
	public static function retry( JobError $error ): self {
		return new self( 'retry', error: $error );
	}

	/**
	 * Report a permanent failure while retaining previously committed progress.
	 *
	 * @param JobError $error Machine-readable reason and public-safe message.
	 *
	 * @return self A step that ends the run as failed when accepted.
	 */
	public static function fail( JobError $error ): self {
		return new self( 'fail', error: $error );
	}
}
