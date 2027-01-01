<?php

namespace Dev4Press\v57\Core\Jobs;

use Closure;
use InvalidArgumentException;

/**
 * Declares a job's display settings and the WordPress capabilities that protect it.
 *
 * Jobs uses the capabilities for public operations and the metric keys to select public summary fields. The
 * remaining display settings describe how the shared panel will present the job.
 */
final class PanelSpec {
	/**
	 * Describe how callers can view and manage this job.
	 *
	 * @param string $title Human-readable job title.
	 * @param string $view_capability Capability required to view status, activity, and findings.
	 * @param string $manage_capability Capability required to start, cancel, or clear runs.
	 * @param string $unit Singular processed-unit label.
	 * @param string $units Plural processed-unit label.
	 * @param array<string, string|Closure> $metrics Public summary fields mapped to labels or value formatters.
	 * @param Closure|null $results_url Optional callback accepting RunRef and returning a results URL or null.
	 * @param Closure|null $activity_message Optional callback accepting an event code and parameters and returning
	 *                                      localized plain text or null to use the default label.
	 *
	 * @throws InvalidArgumentException If either capability is empty.
	 */
	public function __construct(
		public readonly string $title,
		public readonly string $view_capability,
		public readonly string $manage_capability,
		public readonly string $unit = 'item',
		public readonly string $units = 'items',
		public readonly array $metrics = array(),
		public readonly ?Closure $results_url = null,
		public readonly ?Closure $activity_message = null
	) {
		if ( trim( $view_capability ) === '' || trim( $manage_capability ) === '' ) {
			throw new InvalidArgumentException( 'Job capabilities are required.' );
		}
	}
}
