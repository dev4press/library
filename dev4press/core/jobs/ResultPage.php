<?php

namespace Dev4Press\v57\Core\Jobs;

/**
 * Returns one page of committed records and the bounds of its collection.
 *
 * A caller uses the page count to navigate directly to another page. The record count covers all committed
 * pages in the collection.
 */
final class ResultPage {
	/**
	 * Create the response for a result-page query.
	 *
	 * @param ResultQuery $query Collection and page requested by the caller.
	 * @param list<array<string, mixed>> $records Records in the requested page.
	 * @param int $pages Number of committed pages in the collection.
	 * @param int $count Total committed records in the collection.
	 */
	public function __construct(
		public readonly ResultQuery $query,
		public readonly array $records,
		public readonly int $pages,
		public readonly int $count
	) {
	}
}
