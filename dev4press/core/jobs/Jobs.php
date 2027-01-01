<?php

namespace Dev4Press\v57\Core\Jobs;

use Closure;
use Dev4Press\v57\Core\Jobs\Execution\Recovery;
use Dev4Press\v57\Core\Jobs\Storage\OptionStore;
use InvalidArgumentException;

/**
 * Registers job definitions and provides the public API for starting, inspecting, and managing site-owned runs.
 *
 * This service checks the caller's WordPress capabilities for each operation. It delegates changes and
 * consistent reads to OptionStore.
 */
final class Jobs {
	/**
	 * Definitions registered in this PHP request, indexed by their exact keys.
	 *
	 * @var array<string, Definition>
	 */
	private array $definitions = array();

	/**
	 * Keep registry construction within i().
	 */
	private function __construct() {
	}

	/**
	 * Return the request-local registry and API service.
	 *
	 * @return self The shared Jobs instance.
	 */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Associate an exact job key with a definition for the current request.
	 *
	 * @param Definition $job The definition to register. Re-registering the same instance is allowed.
	 *
	 * @throws JobError If the key is invalid or belongs to another definition.
	 */
	public function register( Definition $job ): void {
		$key = $job->key();
		if ( ! RunRef::valid_key( $key ) ) {
			throw new JobError( 'invalid_key', 'The job key is invalid.' );
		}
		if ( isset( $this->definitions[ $key ] ) && $this->definitions[ $key ] !== $job ) {
			throw new JobError( 'duplicate_key', 'Another definition already owns the job key.' );
		}

		$this->definitions[ $key ] = $job;
		Recovery::i()->ensure_scheduled();

		if ( wp_doing_ajax() ) {
			Admin::i();
		}
	}

	/**
	 * List the job keys registered for recovery in this request.
	 *
	 * @return list<string> Exact registered job keys.
	 * @internal
	 */
	public function registered_keys(): array {
		return array_keys( $this->definitions );
	}

	/**
	 * Start a queued run on the current site, or return the active run for this job.
	 *
	 * @param string $key A registered job key.
	 * @param array<string, mixed> $args Requested arguments to normalize before storage.
	 *
	 * @return StartResult The run reference, its effective arguments, and whether it was created.
	 * @throws JobError If the key is unknown, management access is denied, or storage fails.
	 */
	public function start( string $key, array $args = array() ): StartResult {
		$site       = get_current_blog_id();
		$definition = $this->definition( $key );
		$this->authorize( $definition, $site, true );

		$result = OptionStore::i()->start_or_get( $site, $key, $definition->normalize_args( $args ), $definition->policy(), $definition->schema() );
		if ( $result->created ) {
			Recovery::i()->dispatch( $result->run );
		}

		return $result;
	}

	/**
	 * Find the active run or the most recent retained terminal run on the current site.
	 *
	 * @param string $key A registered job key.
	 *
	 * @return RunStatus|null The run snapshot, or null if there is no visible run.
	 * @throws JobError If the key is unknown, viewing access is denied, or storage fails.
	 */
	public function current( string $key ): ?RunStatus {
		$site = get_current_blog_id();
		$this->authorize( $this->definition( $key ), $site );

		return OptionStore::i()->current( $site, $key );
	}

	/**
	 * Read the committed status of an active or retained terminal run.
	 *
	 * @param RunRef $run The exact run reference, including its owning site.
	 *
	 * @return RunStatus The current snapshot of that run.
	 * @throws JobError If the run is unavailable, viewing access is denied, or storage fails.
	 */
	public function status( RunRef $run ): RunStatus {
		$this->authorize( $this->definition( $run->key ), $run->site );

		return OptionStore::i()->status( $run );
	}

	/**
	 * Cancel waiting work immediately or record a cancellation request for an active slice.
	 *
	 * @param RunRef $run The exact run reference.
	 *
	 * @return RunStatus The resulting state, including any already committed terminal outcome.
	 * @throws JobError If the run is unavailable, management access is denied, or storage fails.
	 */
	public function cancel( RunRef $run ): RunStatus {
		$this->authorize( $this->definition( $run->key ), $run->site, true );

		return OptionStore::i()->request_cancel( $run );
	}

	/**
	 * Retire a terminal run and start bounded cleanup of its stored pages.
	 *
	 * @param RunRef $run The terminal run to clear.
	 *
	 * @throws JobError If the run is active or unavailable, management access is denied, or storage fails.
	 */
	public function clear( RunRef $run ): void {
		$this->authorize( $this->definition( $run->key ), $run->site, true );
		OptionStore::i()->clear_terminal( $run );
	}

	/**
	 * Read a consistent status and activity page and expose the configured metrics and allowed actions.
	 *
	 * @param RunRef $run The run to report on.
	 * @param int $after Last event sequence already seen. Use zero for the first read.
	 *
	 * @return Report The caller's view of the run and its activity cursor.
	 * @throws InvalidArgumentException If the activity cursor is negative.
	 * @throws JobError If the run is unavailable, viewing access is denied, or storage fails.
	 */
	public function report( RunRef $run, int $after = 0 ): Report {
		$panel = $this->authorize( $this->definition( $run->key ), $run->site );

		return $this->visible_report( $panel, OptionStore::i()->read_report( $run, $after ) );
	}

	/**
	 * Read the current run and its activity from the same storage transaction.
	 *
	 * @param string $key Registered job key.
	 * @param string $seen_run Run ID that owns the caller's activity cursor.
	 * @param int $after Last activity sequence seen for that run.
	 * @return Report|null Authorized report, or null if no run is retained.
	 * @throws InvalidArgumentException If the cursor is negative.
	 * @throws JobError If access is denied or the report cannot be read.
	 */
	public function current_report( string $key, string $seen_run = '', int $after = 0 ): ?Report {
		$site   = get_current_blog_id();
		$panel  = $this->authorize( $this->definition( $key ), $site );
		$report = OptionStore::i()->read_current_report( $site, $key, $seen_run, $after );

		return $report === null ? null : $this->visible_report( $panel, $report );
	}

	/**
	 * Restrict actions and format only the summary fields declared public by the job.
	 *
	 * @param PanelSpec $panel Authorized job's panel settings.
	 * @param Report $report Consistent store snapshot.
	 * @return Report Report filtered for the current user.
	 */
	private function visible_report( PanelSpec $panel, Report $report ): Report {
		$actions = $this->can( $report->status->run->site, $panel->manage_capability ) ? $report->actions : array();
		$metrics = array();

		foreach ( $panel->metrics as $field => $formatter ) {
			if ( array_key_exists( $field, $report->metrics ) ) {
				$value             = $report->metrics[ $field ];
				$metrics[ $field ] = $formatter instanceof Closure ? $formatter( $value ) : $value;
			}
		}

		return new Report( $report->status, $actions, $metrics, $report->events, $report->next, $report->more, $report->truncated );
	}

	/**
	 * Read one page of committed findings, including partial results from an unfinished run.
	 *
	 * @param RunRef $run The run whose results should be read.
	 * @param ResultQuery $query Collection and zero-based page number.
	 *
	 * @return ResultPage The page and collection bounds at the time of the read.
	 * @throws JobError If the run is unavailable, viewing access is denied, or storage fails.
	 */
	public function results( RunRef $run, ResultQuery $query ): ResultPage {
		$this->authorize( $this->definition( $run->key ), $run->site );

		return OptionStore::i()->read_results( $run, $query );
	}

	/**
	 * Resolve the registered definition by exact key for engine integration.
	 *
	 * @param string $key The key supplied by the caller.
	 *
	 * @return Definition The request-local definition.
	 * @throws JobError If the key is invalid or unregistered.
	 */
	public function definition( string $key ): Definition {
		if ( ! RunRef::valid_key( $key ) ) {
			throw new JobError( 'invalid_key', 'The job key is invalid.' );
		}

		return $this->definitions[ $key ] ?? throw new JobError( 'unknown_job', 'The job is not registered.' );
	}

	/**
	 * Check the requested capability on the owning site before accessing the run.
	 *
	 * @param Definition $definition The definition supplying the capabilities.
	 * @param int $site WordPress site ID.
	 * @param bool $manage Whether the operation requires management access.
	 *
	 * @return PanelSpec The job's panel configuration after authorization succeeds.
	 * @throws JobError If the site is unavailable or the capability check fails.
	 */
	private function authorize( Definition $definition, int $site, bool $manage = false ): PanelSpec {
		if ( $site !== get_current_blog_id() && ( ! is_multisite() || ! get_site( $site ) ) ) {
			throw new JobError( 'site_unavailable', 'The job site is unavailable.' );
		}
		$panel      = $definition->panel();
		$capability = $manage ? $panel->manage_capability : $panel->view_capability;
		if ( ! $this->can( $site, $capability ) ) {
			throw new JobError( 'forbidden', 'You do not have permission to access this job.' );
		}

		return $panel;
	}

	/**
	 * Check the current user's capability in the specified site's context.
	 *
	 * @param int $site Site on which to check the capability.
	 * @param string $capability WordPress capability name.
	 *
	 * @return bool Whether the user has the capability.
	 */
	private function can( int $site, string $capability ): bool {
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
