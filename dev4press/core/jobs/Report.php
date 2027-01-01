<?php

namespace Dev4Press\v57\Core\Jobs;

/**
 * Combines a committed run snapshot with the actions, metrics, and activity visible to its reader.
 *
 * Feed next back into a later report request to continue reading activity. The truncation flag indicates that
 * some older events have already been retired.
 */
final class Report {
	/**
	 * Bundle status with one page of activity and the caller's view of the run.
	 *
	 * @param RunStatus $status Status from the revision used to read the activities.
	 * @param list<string> $actions Available action identifiers for this reader.
	 * @param array<string, mixed> $metrics Public summary metrics selected by Jobs.
	 * @param list<array<string, mixed>> $events Committed events in sequence order.
	 * @param int $next Last sequence returned, or the current cursor if no later event was found.
	 * @param bool $more Whether additional events follow next.
	 * @param bool $truncated Whether the requested cursor predates retained history.
	 */
	public function __construct(
		public readonly RunStatus $status,
		public readonly array $actions,
		public readonly array $metrics,
		public readonly array $events,
		public readonly int $next,
		public readonly bool $more,
		public readonly bool $truncated
	) {
	}
}
