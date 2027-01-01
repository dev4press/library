<?php

namespace Dev4Press\v57\Core\Jobs;

use Dev4Press\v57\Core\Jobs\Storage\OptionStore;

/** Registry and capability-checked API for site-scoped jobs. */
final class Jobs {
	private array $definitions = array();

	private function __construct() {
	}

	public static function i() : self {
		static $instance;

		return $instance ??= new self();
	}

	/** Register one definition instance for an exact, namespaced key. */
	public function register( Definition $job ) : void {
		$key = $job->key();
		if ( ! RunRef::valid_key( $key ) ) {
			throw new JobError( 'invalid_key', 'The job key is invalid.' );
		}
		if ( isset( $this->definitions[ $key ] ) && $this->definitions[ $key ] !== $job ) {
			throw new JobError( 'duplicate_key', 'Another definition already owns the job key.' );
		}

		$this->definitions[ $key ] = $job;
	}

	/** Create a queued run on the current site, or return the active run. */
	public function start( string $key, array $args = array() ) : StartResult {
		$site = get_current_blog_id();
		$definition = $this->definition( $key );
		$this->authorize( $definition, $site, true );

		return OptionStore::i()->start_or_get( $site, $key, $definition->normalize_args( $args ), $definition->policy(), $definition->schema() );
	}

	/** Read the active run or the newest retained run on the current site. */
	public function current( string $key ) : ?RunStatus {
		$site = get_current_blog_id();
		$this->authorize( $this->definition( $key ), $site );

		return OptionStore::i()->current( $site, $key );
	}

	/** Read the identified run, including retained terminal runs. */
	public function status( RunRef $run ) : RunStatus {
		$this->authorize( $this->definition( $run->key ), $run->site );

		return OptionStore::i()->status( $run );
	}

	/** Request interruption or return a terminal outcome already committed. */
	public function cancel( RunRef $run ) : RunStatus {
		$this->authorize( $this->definition( $run->key ), $run->site, true );

		return OptionStore::i()->request_cancel( $run );
	}

	/** Clear a terminal run without affecting any other run. */
	public function clear( RunRef $run ) : void {
		$this->authorize( $this->definition( $run->key ), $run->site, true );
		OptionStore::i()->clear_terminal( $run );
	}

	/** Read committed activity and derive actions for the current user. */
	public function report( RunRef $run, int $after = 0 ) : Report {
		$panel = $this->authorize( $this->definition( $run->key ), $run->site );
		$report = OptionStore::i()->read_report( $run, $after );
		$actions = $this->can( $run->site, $panel->manage_capability ) ? $report->actions : array();

		$metrics = array();
		foreach ( $panel->metrics as $field => $formatter ) {
			if ( array_key_exists( $field, $report->metrics ) ) {
				$value = $report->metrics[ $field ];
				$metrics[ $field ] = $formatter instanceof \Closure ? $formatter( $value ) : $value;
			}
		}

		return new Report( $report->status, $actions, $metrics, $report->events, $report->next, $report->more, $report->truncated );
	}

	/** Read a result page, including acknowledged findings in partial runs. */
	public function results( RunRef $run, ResultQuery $query ) : ResultPage {
		$this->authorize( $this->definition( $run->key ), $run->site );

		return OptionStore::i()->read_results( $run, $query );
	}

	/** Resolve a registered definition for the engine. */
	public function definition( string $key ) : Definition {
		if ( ! RunRef::valid_key( $key ) ) {
			throw new JobError( 'invalid_key', 'The job key is invalid.' );
		}

		return $this->definitions[ $key ] ?? throw new JobError( 'unknown_job', 'The job is not registered.' );
	}

	private function authorize( Definition $definition, int $site, bool $manage = false ) : PanelSpec {
		if ( $site !== get_current_blog_id() && ( ! is_multisite() || ! get_site( $site ) ) ) {
			throw new JobError( 'site_unavailable', 'The job site is unavailable.' );
		}
		$panel = $definition->panel();
		$capability = $manage ? $panel->manage_capability : $panel->view_capability;
		if ( ! $this->can( $site, $capability ) ) {
			throw new JobError( 'forbidden', 'You do not have permission to access this job.' );
		}

		return $panel;
	}

	private function can( int $site, string $capability ) : bool {
		if ( $site === get_current_blog_id() ) {
			return current_user_can( $capability );
		}

		switch_to_blog( $site );
		try {
			return current_user_can( $capability );
		} finally {
			restore_current_blog();
		}
	}
}
