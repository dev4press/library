<?php

namespace Dev4Press\v57\Core\Jobs;

/** Display labels and authorization for a registered job. */
final class PanelSpec {
	public function __construct(
		public readonly string $title,
		public readonly string $view_capability,
		public readonly string $manage_capability,
		public readonly string $unit = 'item',
		public readonly string $units = 'items',
		public readonly array $metrics = array(),
		public readonly ?\Closure $results_url = null
	) {
		if ( trim( $view_capability ) === '' || trim( $manage_capability ) === '' ) {
			throw new \InvalidArgumentException( 'Job capabilities are required.' );
		}
	}
}
