<?php

namespace Dev4Press\v57\Core\Jobs;

/** Stateless plugin implementation of one job type. */
abstract class Definition {
	protected function __construct() {
	}

	/** Return one definition per concrete class for this request. */
	final public static function i() : static {
		static $instances = array();

		return $instances[ static::class ] ??= new static();
	}

	abstract public function key() : string;
	abstract public function panel() : PanelSpec;
	abstract public function initialize( StartContext $start ) : Step;
	abstract public function process( WorkContext $work ) : Step;

	public function policy() : Policy {
		return new Policy();
	}

	/** Return validated, persistable arguments safe to expose to authorized viewers. */
	public function normalize_args( array $args ) : array {
		return $args;
	}

	public function schema() : int {
		return 1;
	}

	public function hydrate_checkpoint( array $fields, int $schema ) : array|object {
		$this->require_schema( $schema );

		return $fields;
	}

	public function hydrate_summary( array $fields, int $schema ) : array|object {
		$this->require_schema( $schema );

		return $fields;
	}

	private function require_schema( int $schema ) : void {
		if ( $schema !== $this->schema() ) {
			throw new JobError( 'incompatible_schema', 'Start a new run to use the current job definition.' );
		}
	}
}
