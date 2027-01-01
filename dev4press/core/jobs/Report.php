<?php

namespace Dev4Press\v57\Core\Jobs;

/** Consistent run snapshot and one page of its activity. */
final class Report {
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
