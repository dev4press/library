<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\RunStatus;

/**
 * Holds a leased terminal notification and the snapshot captured with its commit.
 *
 * @internal
 */
final class CompletionNotice {
	/**
	 * Capture the fields needed to deliver and acknowledge one notification.
	 *
	 * @param RunStatus $status Terminal snapshot passed to listeners.
	 * @param string $option Private outbox option name for this lease.
	 * @param string $token Ownership token for this attempt.
	 */
	public function __construct(
		public readonly RunStatus $status,
		public readonly string $option,
		public readonly string $token
	) {
	}
}
