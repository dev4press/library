<?php

namespace Dev4Press\v57\Core\Jobs;

/** Committed records and collection bounds for the requested page. */
final class ResultPage {
	public function __construct(
		public readonly ResultQuery $query,
		public readonly array $records,
		public readonly int $pages,
		public readonly int $count
	) {
	}
}
