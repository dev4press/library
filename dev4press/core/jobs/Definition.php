<?php

namespace Dev4Press\v57\Core\Jobs;

/**
 * Defines the plugin callbacks and field format for one registered job type.
 *
 * Extend this class for each distinct job. Keep per-run data in the supplied context and returned step so the
 * same instance can serve multiple runs and sites.
 */
abstract class Definition {
	/**
	 * Allow construction through the per-class singleton.
	 */
	protected function __construct() {
	}

	/**
	 * Return the definition instance for the concrete subclass in this PHP request.
	 *
	 * @return static The same instance on subsequent calls.
	 */
	final public static function i(): static {
		static $instances = array();

		return $instances[ static::class ] ??= new static();
	}

	/**
	 * Provide the stable key used to register the definition and address its runs.
	 *
	 * @return string The slash-separated key accepted by RunRef::valid_key().
	 */
	abstract public function key(): string;

	/**
	 * Declare display labels, exposed metrics, and the capabilities for job commands.
	 *
	 * @return PanelSpec The job's panel configuration.
	 */
	abstract public function panel(): PanelSpec;

	/**
	 * Prepare the initial checkpoint and summary from the effective start arguments.
	 *
	 * @param StartContext $start The run reference and validated arguments.
	 *
	 * @return Step Initial progress, an empty-workload completion, or an error outcome.
	 */
	abstract public function initialize( StartContext $start ): Step;

	/**
	 * Resume work from the last committed checkpoint.
	 *
	 * @param WorkContext $work The run inputs, hydrated fields, and interruption check.
	 *
	 * @return Step Proposed changes to commit with the slice's progress.
	 */
	abstract public function process( WorkContext $work ): Step;

	/**
	 * Choose the execution and retention settings captured when a new run starts.
	 *
	 * @return Policy The default policy unless the definition overrides it.
	 */
	public function policy(): Policy {
		return new Policy();
	}

	/**
	 * Validate and normalize the inputs provided by the caller.
	 *
	 * @param array<string, mixed> $args Requested arguments.
	 *
	 * @return array<string, mixed> JSON-compatible fields safe to expose to authorized callers.
	 */
	public function normalize_args( array $args ): array {
		return $args;
	}

	/**
	 * Identify the persisted checkpoint and summary format for new runs.
	 *
	 * @return positive-int The definition's schema version.
	 */
	public function schema(): int {
		return 1;
	}

	/**
	 * Convert saved resume fields into the value expected by process().
	 *
	 * @param array<string, mixed> $fields Decoded checkpoint fields.
	 * @param int $schema Definition schema recorded when the run started.
	 *
	 * @return array<string, mixed>|object The checkpoint exposed by WorkContext.
	 * @throws JobError If the default implementation cannot read the stored schema.
	 */
	public function hydrate_checkpoint( array $fields, int $schema ): array|object {
		$this->require_schema( $schema );

		return $fields;
	}

	/**
	 * Convert saved summary fields into the value expected by process().
	 *
	 * @param array<string, mixed> $fields Decoded summary fields.
	 * @param int $schema Definition schema recorded when the run started.
	 *
	 * @return array<string, mixed>|object The summary exposed by WorkContext.
	 * @throws JobError If the default implementation cannot read the stored schema.
	 */
	public function hydrate_summary( array $fields, int $schema ): array|object {
		$this->require_schema( $schema );

		return $fields;
	}

	/**
	 * Check compatibility for the default field hydrators.
	 *
	 * @param int $schema Schema stored with the run.
	 *
	 * @throws JobError If the definition cannot resume this run (incompatible_schema).
	 */
	private function require_schema( int $schema ): void {
		if ( $schema !== $this->schema() ) {
			throw new JobError( 'incompatible_schema', 'Start a new run to use the current job definition.' );
		}
	}
}
