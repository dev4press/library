<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\JobError;
use Dev4Press\v57\Core\Jobs\Policy;
use Dev4Press\v57\Core\Jobs\Report;
use Dev4Press\v57\Core\Jobs\ResultPage;
use Dev4Press\v57\Core\Jobs\ResultQuery;
use Dev4Press\v57\Core\Jobs\RunRef;
use Dev4Press\v57\Core\Jobs\RunStatus;
use Dev4Press\v57\Core\Jobs\StartResult;
use Dev4Press\v57\Core\Jobs\Step;
use InvalidArgumentException;
use JsonException;
use mysqli_sql_exception;

/**
 * Persists site-owned job runs as versioned WordPress options and enforces ownership of each slice.
 *
 * Each job key has one slot per site. The slot serializes starts and transitions while separate run headers and
 * pages retain committed progress and findings. Jobs authorizes public calls before invoking the store.
 *
 * @internal
 */
final class OptionStore {
	/**
	 * Versioned option namespace reserved for jobs storage.
	 */
	private const PREFIX = 'd4p_jobs_v57_1_';
	/**
	 * Initial slot state with no active run or retained history.
	 */
	private const EMPTY_SLOT = array( 'active' => null, 'completed' => null, 'history' => array() );

	/** Seconds an owner has to acknowledge a terminal notification delivery. */
	private const NOTIFICATION_LEASE = 120;

	/**
	 * Return the request-local options store.
	 *
	 * @return self The shared storage service.
	 */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Create a queued run and publish its slot pointer in one transaction, or return the existing active run.
	 *
	 * @param int $site Owning WordPress site ID.
	 * @param string $key Registered exact job key.
	 * @param array<string, mixed> $args Normalized, display-safe arguments.
	 * @param Policy $policy Execution and retention limits to capture for a new run.
	 * @param int $schema Definition's persisted field version.
	 *
	 * @return StartResult Run identity, effective arguments, and creation flag.
	 * @throws JobError If the payload or transactional storage is invalid or the write fails.
	 */
	public function start_or_get( int $site, string $key, array $args, Policy $policy, int $schema ): StartResult {
		$run = new RunRef( $site, $key, wp_generate_uuid4() );
		Pages::fields( $args );
		if ( $schema < 1 ) {
			throw new JobError( 'invalid_payload', 'The job schema must be positive.' );
		}

		return $this->transaction( $site, function ( OptionTransaction $tx ) use ( $run, $args, $policy, $schema ) {
			$slot_name = $this->slot( $run->key );
			$slot      = $tx->lock_slot( $slot_name, self::EMPTY_SLOT );
			if ( $slot['active'] !== null ) {
				$current = new RunRef( $run->site, $run->key, $slot['active'] );
				$header  = $this->header( $tx, $current );

				return new StartResult( $current, $header['args'], false );
			}

			$now            = $tx->now();
			$header         = array(
				'key'                 => $run->key,
				'schema'              => $schema,
				'args'                => $args,
				'policy'              => get_object_vars( $policy ),
				'state'               => 'queued',
				'phase'               => 'initialize',
				'generation'          => 1,
				'revision'            => 1,
				'token'               => null,
				'expires_at'          => null,
				'due_at'              => $now,
				'started_at'          => $now,
				'last_progress_at'    => null,
				'heartbeat_at'        => null,
				'finished_at'         => null,
				'checkpoint'          => '{}',
				'checkpoint_revision' => 1,
				'summary'             => '{}',
				'processed'           => 0,
				'total'               => null,
				'accuracy'            => null,
				'yield_reason'        => null,
				'slices'              => 0,
				'attempts'            => 0,
				'yields'              => 0,
				'crashes'             => 0,
				'error'               => null,
				'dispatch_error'      => null,
				'notification_error'  => null,
				'results'             => array(),
				'activity'            => array( 'first' => 0, 'pages' => 0, 'count' => 0 ),
				'cleared'             => false,
			);
			$slot['active'] = $run->id;
			$tx->write( $this->name( $run ), $header );
			$tx->write( $slot_name, $slot );

			return new StartResult( $run, $args, true );
		}, true );
	}

	/**
	 * Grant one due delivery exclusive authority to publish the next step.
	 *
	 * @param RunRef $run Run targeted by the delivery.
	 * @param int $generation Expected delivery generation.
	 *
	 * @return Claim|null Ownership receipt, or null if the delivery is stale, early, or already claimed.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function claim( RunRef $run, int $generation ): ?Claim {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $generation ) {
			$now = $tx->now();
			if (
				$slot['active'] !== $run->id || $header['generation'] !== $generation ||
				! in_array( $header['state'], array( 'queued', 'retry_wait' ), true ) || $header['due_at'] > $now
			) {
				return null;
			}

			$header['state']          = 'running';
			$header['token']          = bin2hex( random_bytes( 24 ) );
			$header['expires_at']     = $now + $header['policy']['lease_seconds'];
			$header['heartbeat_at']   = $now;
			$header['due_at']         = null;
			$header['dispatch_error'] = null;
			++ $header['slices'];
			++ $header['revision'];
			$tx->write( $this->name( $run ), $header );

			return new Claim( $run, $generation, $header['revision'], $header['token'], $header['expires_at'], $header );
		} );
	}

	/**
	 * Publish an owned step and its pages atomically, or acknowledge a pending cancellation.
	 *
	 * @param Claim $claim Ownership receipt issued at the beginning of the slice.
	 * @param Step $step Proposed progress or outcome from the slice.
	 *
	 * @return RunStatus The committed state after the operation.
	 * @throws JobError If the claim expired or was superseded, the step is invalid, or storage fails.
	 */
	public function commit_step( Claim $claim, Step $step ): RunStatus {
		$run = $claim->run;

		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $claim, $step ) {
			$now = $tx->now();
			if (
				$slot['active'] !== $run->id || $header['generation'] !== $claim->generation ||
				$header['token'] !== $claim->token || $header['expires_at'] <= $now
			) {
				throw new JobError( 'stale_claim', 'This slice no longer owns the run.' );
			}

			// Cancellation changes the revision and takes priority over an otherwise valid step.
			if ( $header['state'] === 'cancelling' ) {
				$this->finish( $tx, $run, $slot, $header, 'cancelled', $now );
			} elseif ( $header['state'] !== 'running' || $header['revision'] !== $claim->revision ) {
				throw new JobError( 'stale_claim', 'This slice no longer owns the run revision.' );
			} else {
				$this->apply_step( $tx, $run, $slot, $header, $step, $now );
			}

			if ( $claim->expires_at <= $tx->now() ) {
				throw new JobError( 'stale_claim', 'This slice lost its lease before publication.' );
			}
			$this->publish( $tx, $run, $header );

			return $this->snapshot( $run, $header );
		} );
	}

	/**
	 * End an owned slice with an explicit yield and queue the next delivery.
	 *
	 * @param Claim $claim Ownership receipt for the slice being released.
	 * @param string $reason Reason the slice yielded at its current checkpoint.
	 * @param int $due_at Earliest Unix timestamp for the next delivery.
	 *
	 * @return RunStatus The resulting state, including cancellation or yield-limit failure when applicable.
	 * @throws JobError If the claim is stale, the yield is invalid, or storage fails.
	 */
	public function release_due( Claim $claim, string $reason, int $due_at ): RunStatus {
		$checkpoint = json_decode( $claim->header['checkpoint'], true, 64, JSON_THROW_ON_ERROR );

		return $this->commit_step( $claim, Step::advance( $checkpoint, 0, array(
			'yield_reason' => $reason,
			'due_at'       => $due_at
		) ) );
	}

	/**
	 * Cancel waiting work immediately or set a running owner's state to cancelling.
	 *
	 * @param RunRef $run Exact run to cancel.
	 *
	 * @return RunStatus Updated status or the existing terminal outcome.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function request_cancel( RunRef $run ): RunStatus {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run ) {
			$status = $this->snapshot( $run, $header );
			if ( $status->terminal() || $header['state'] === 'cancelling' ) {
				return $status;
			}

			if ( $header['state'] === 'running' && $header['expires_at'] > $tx->now() ) {
				$header['state'] = 'cancelling';
			} else {
				$this->finish( $tx, $run, $slot, $header, 'cancelled', $tx->now() );
			}
			$this->publish( $tx, $run, $header );

			return $this->snapshot( $run, $header );
		} );
	}

	/**
	 * Invalidate an expired lease and finalize cancellation, retry replay-safe work, or fail the run.
	 *
	 * @param RunRef $run Run to inspect for expired ownership.
	 *
	 * @return RunStatus Current status, including any recovery transition.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function recover_expired( RunRef $run ): RunStatus {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run ) {
			$now = $tx->now();
			if ( ! in_array( $header['state'], array(
					'running',
					'cancelling'
				), true ) || $header['expires_at'] > $now
			) {
				return $this->snapshot( $run, $header );
			}

			if ( $header['state'] === 'cancelling' ) {
				$this->finish( $tx, $run, $slot, $header, 'cancelled', $now );
			} else {
				++ $header['crashes'];
				$error           = new JobError( 'lease_expired', 'The previous slice lost its lease.' );
				$header['error'] = $this->error( $header, $error );
				if ( $header['policy']['replay_safe'] && $header['crashes'] < $header['policy']['max_crashes'] ) {
					$this->queue( $header, 'retry_wait', $now + $this->delay( $header, $header['crashes'] ) );
				} else {
					$this->finish( $tx, $run, $slot, $header, 'failed', $now );
				}
			}
			$this->publish( $tx, $run, $header );

			return $this->snapshot( $run, $header );
		} );
	}

	/**
	 * Find the active run or the latest retained terminal run in a site's job slot.
	 *
	 * @param int $site Owning WordPress site ID.
	 * @param string $key Exact job key.
	 *
	 * @return RunStatus|null Snapshot of the selected run, or null if the slot has no visible run.
	 * @throws JobError If the site is unavailable or storage fails.
	 */
	public function current( int $site, string $key ): ?RunStatus {
		return $this->transaction( $site, function ( OptionTransaction $tx ) use ( $site, $key ) {
			$slot = $tx->read( $this->slot( $key ), true ) ?? self::EMPTY_SLOT;
			$id   = $slot['active'] ?? $slot['history'][0] ?? null;
			if ( $id === null ) {
				return null;
			}

			$run = new RunRef( $site, $key, $id );

			return $this->snapshot( $run, $this->header( $tx, $run ) );
		} );
	}

	/**
	 * Read the public status fields for a specific run.
	 *
	 * @param RunRef $run Exact run to read.
	 *
	 * @return RunStatus A committed snapshot of the run.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function status( RunRef $run ): RunStatus {
		return $this->with_run( $run, fn( OptionTransaction $tx, array $slot, array $header ) => $this->snapshot( $run, $header ) );
	}

	/**
	 * Inspect the stored delivery intent and lease timing for recovery.
	 *
	 * @param RunRef $run Run whose delivery state is needed.
	 *
	 * @return array{generation: int, state: string, due_at: int|null, expires_at: int|null, transport: string} Current delivery intent.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function delivery_state( RunRef $run ): array {
		return $this->with_run( $run, fn( OptionTransaction $tx, array $slot, array $header ) => array_intersect_key(
			                                                                                         $header, array_flip( array(
				                                                                                         'generation',
				                                                                                         'state',
				                                                                                         'due_at',
				                                                                                         'expires_at'
			                                                                                         ) )
		                                                                                         ) + array( 'transport' => $header['policy']['delivery'] ?? 'cron' ) );
	}

	/**
	 * Record a transport failure while the same delivery is waiting to be claimed.
	 *
	 * @param RunRef $run Exact run whose delivery failed.
	 * @param int $generation Delivery generation.
	 * @param string $code Public-safe transport diagnostic.
	 */
	public function record_dispatch_error( RunRef $run, int $generation, string $code ): void {
		$this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $generation, $code ) {
			if (
				$slot['active'] === $run->id && $header['generation'] === $generation &&
				$header['due_at'] !== null && ( $header['dispatch_error'] ?? null ) !== $code
			) {
				$header['dispatch_error'] = $code;
				$this->publish( $tx, $run, $header );
			}
		} );
	}

	/**
	 * Check for cancellation and valid ownership between units using the database clock.
	 *
	 * @param Claim $claim Current slice ownership receipt.
	 *
	 * @return bool Whether the owner may continue doing work.
	 */
	public function can_work( Claim $claim ): bool {
		return $this->with_run( $claim->run, static function ( OptionTransaction $tx, array $slot, array $header ) use ( $claim ) {
			return $slot['active'] === $claim->run->id && $header['state'] === 'running' &&
			       $header['generation'] === $claim->generation && $header['token'] === $claim->token &&
			       $header['expires_at'] > $tx->now();
		} );
	}

	/**
	 * Claim the earliest due terminal notification for a job's site-local outbox.
	 *
	 * @param int $site Owning WordPress site ID.
	 * @param string $key Registered job key.
	 *
	 * @return CompletionNotice|null Leased notification, or null when there is no eligible delivery.
	 */
	public function claim_notification( int $site, string $key ): ?CompletionNotice {
		return $this->transaction( $site, function ( OptionTransaction $tx ) use ( $site, $key ) {
			$tx->read( $this->slot( $key ), true );
			$name = $tx->first_name( $this->notification_prefix( $key ) );
			if ( $name === null ) {
				return null;
			}

			$notice = $tx->read( $name, true );
			$now    = $tx->now();
			if ( $notice['due_at'] > $now ) {
				return null;
			}

			$run = new RunRef( $site, $key, $notice['id'] );
			$tx->delete( $name );
			if ( $notice['attempts'] >= $notice['limit'] ) {
				$this->notification_error( $tx, $run, 'notification_lease_expired' );

				return null;
			}

			++ $notice['attempts'];
			$notice['token']  = bin2hex( random_bytes( 24 ) );
			$notice['due_at'] = $now + self::NOTIFICATION_LEASE;
			$leased           = $this->notification_name( $run, $notice['due_at'] );
			$tx->write( $leased, $notice );

			return new CompletionNotice( new RunStatus( $run, ...$notice['status'] ), $leased, $notice['token'] );
		} );
	}

	/**
	 * Acknowledge a notification or schedule its retry independently of the terminal outcome.
	 *
	 * @param CompletionNotice $delivery Ownership receipt for the listener attempt.
	 * @param bool $success Whether the listeners returned successfully.
	 */
	public function finish_notification( CompletionNotice $delivery, bool $success ): void {
		$run = $delivery->status->run;
		$this->transaction( $run->site, function ( OptionTransaction $tx ) use ( $run, $delivery, $success ) {
			$tx->read( $this->slot( $run->key ), true );
			$notice = $tx->read( $delivery->option, true );
			$now    = $tx->now();
			if ( $notice === null || $notice['token'] !== $delivery->token || $notice['due_at'] <= $now ) {
				return;
			}

			$tx->delete( $delivery->option );
			$this->notification_error( $tx, $run, $success ? null : 'notification_failed' );
			if ( ! $success && $notice['attempts'] < $notice['limit'] ) {
				$notice['token']  = null;
				$notice['due_at'] = $now + min( 300, 5 * 2 ** ( $notice['attempts'] - 1 ) );
				$tx->write( $this->notification_name( $run, $notice['due_at'] ), $notice );
			}
		} );
	}

	/**
	 * Read the run header and an activity page under the same slot lock.
	 *
	 * @param RunRef $run Run to report on.
	 * @param int $after Last activity sequence seen by the caller, or zero.
	 *
	 * @return Report Consistent snapshot with unfiltered summary and state-based actions for Jobs to filter.
	 * @throws InvalidArgumentException If the activity cursor is negative.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function read_report( RunRef $run, int $after = 0 ): Report {
		if ( $after < 0 ) {
			throw new InvalidArgumentException( 'Invalid activity cursor.' );
		}

		return $this->with_run( $run, fn( OptionTransaction $tx, array $slot, array $header ) => $this->report_page( $tx, $run, $slot, $header, $after ) );
	}

	/**
	 * Select the current run and read its page while holding the job slot lock.
	 *
	 * @param int $site Current WordPress site ID.
	 * @param string $key Registered job key.
	 * @param string $seen_run Run ID that owns the supplied cursor.
	 * @param int $after Last activity sequence seen for that run.
	 * @return Report|null Current report, or null if no run is retained.
	 * @throws InvalidArgumentException If the cursor is negative.
	 * @throws JobError If the report cannot be read.
	 */
	public function read_current_report( int $site, string $key, string $seen_run, int $after ): ?Report {
		if ( $after < 0 ) {
			throw new InvalidArgumentException( 'Invalid activity cursor.' );
		}

		return $this->transaction( $site, function ( OptionTransaction $tx ) use ( $site, $key, $seen_run, $after ) {
			$slot = $tx->read( $this->slot( $key ), true ) ?? self::EMPTY_SLOT;
			$id   = $slot['active'] ?? $slot['history'][0] ?? null;

			if ( $id === null ) {
				return null;
			}

			$run = new RunRef( $site, $key, $id );

			return $this->report_page( $tx, $run, $slot, $this->header( $tx, $run ), $id === $seen_run ? $after : 0 );
		} );
	}

	/**
	 * Assemble a report while the caller's transaction holds the slot and run locks.
	 *
	 * @param OptionTransaction $tx Active site transaction.
	 * @param RunRef $run The selected run.
	 * @param array $slot Locked job slot.
	 * @param array $header Locked run header.
	 * @param int $after Last sequence seen for this run.
	 * @return Report One consistent activity page and its run snapshot.
	 */
	private function report_page( OptionTransaction $tx, RunRef $run, array $slot, array $header, int $after ): Report {
		$bounds    = $header['activity'];
		$events    = array();
		$truncated = false;

		for ( $page = $bounds['first']; $page < $bounds['pages']; ++ $page ) {
			$items = $tx->read( $this->activity( $run ) . $page ) ?? array();

			if ( $page === $bounds['first'] && $items ) {
				$truncated = $after < $items[0]['sequence'] - 1;
			}

			$events = array_values( array_filter( $items, static fn( array $event ) => $event['sequence'] > $after ) );

			if ( $events ) {
				break;
			}
		}

		$next = $events ? end( $events )['sequence'] : min( $after, $bounds['count'] );

		$status  = $this->snapshot( $run, $header );
		$actions = $status->terminal() ? array( 'clear' ) : array();

		if ( $slot['active'] === null ) {
			$actions[] = 'start';
		} elseif ( $slot['active'] === $run->id && $header['state'] !== 'cancelling' ) {
			$actions[] = 'cancel';
		}

		return new Report( $status, $actions, $this->decode_fields( $header['summary'] ),
			$events, $next, $next < $bounds['count'], $truncated );
	}

	/**
	 * Read a directly addressed collection page and its committed bounds.
	 *
	 * @param RunRef $run Run that owns the findings.
	 * @param ResultQuery $query Collection and page to fetch.
	 *
	 * @return ResultPage Requested records and collection bounds.
	 * @throws JobError If the run is unavailable or storage fails.
	 */
	public function read_results( RunRef $run, ResultQuery $query ): ResultPage {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $query ) {
			$bounds  = $header['results'][ $query->collection ] ?? array( 'pages' => 0, 'count' => 0 );
			$records = $query->page < $bounds['pages'] ?
				$tx->read( $this->result( $run, $query->collection ) . $query->page ) : array();

			return new ResultPage( $query, $records ?? array(), $bounds['pages'], $bounds['count'] );
		} );
	}

	/**
	 * Retire a specific terminal run, then attempt the first bounded page purge.
	 *
	 * @param RunRef $run Exact run to remove.
	 *
	 * @throws JobError If the run is unavailable or active, or storage fails.
	 */
	public function clear_terminal( RunRef $run ): void {
		$this->transaction( $run->site, function ( OptionTransaction $tx ) use ( $run ) {
			$slot   = $tx->read( $this->slot( $run->key ), true ) ?? self::EMPTY_SLOT;
			$header = $tx->read( $this->name( $run ), true );
			if ( $header === null || $header['key'] !== $run->key ) {
				throw new JobError( 'missing_run', 'The job run could not be found.' );
			}
			if ( ! $this->snapshot( $run, $header )->terminal() ) {
				throw new JobError( 'active_run', 'Only a terminal run can be cleared.' );
			}

			$this->retire( $tx, $run, $slot, $header );
			$tx->write( $this->slot( $run->key ), $slot );
		} );

		$this->purge_retired( $run );
	}

	/**
	 * Delete one bounded page batch for a retired run.
	 *
	 * @param RunRef $run Retired run to purge.
	 *
	 * @return bool Whether the run is now fully removed or was already absent.
	 * @throws JobError If storage fails.
	 */
	public function purge_retired( RunRef $run ): bool {
		return $this->transaction( $run->site, function ( OptionTransaction $tx ) use ( $run ) {
			$tx->read( $this->slot( $run->key ), true );
			$header = $tx->read( $this->name( $run ), true );
			if ( $header === null || ! $header['cleared'] ) {
				return $header === null;
			}

			if ( $tx->delete_pages( $this->name( $run ) . '_', 32 ) === 32 ) {
				return false;
			}

			$tx->delete( $this->name( $run ) );
			$tx->delete( $this->retired_prefix( $run->key ) . $run->id );

			return true;
		} );
	}

	/**
	 * Find a retirement marker for this job and purge one batch of its pages.
	 *
	 * @param int $site Owning WordPress site ID.
	 * @param string $key Exact job key.
	 *
	 * @throws JobError If the site is unavailable or storage fails.
	 */
	public function collect_retired( int $site, string $key ): void {
		$prefix = $this->retired_prefix( $key );
		$name   = $this->transaction( $site, fn( OptionTransaction $tx ) => $tx->first_name( $prefix ) );
		if ( $name !== null ) {
			$this->purge_retired( new RunRef( $site, $key, substr( $name, strlen( $prefix ) ) ) );
		}
	}

	/**
	 * Apply one validated owner's proposed outcome to the locked run and slot.
	 *
	 * @param OptionTransaction $tx Active transaction.
	 * @param RunRef $run Run receiving the step.
	 * @param array<string, mixed> $slot Locked job slot to update on completion or failure.
	 * @param array<string, mixed> $header Locked run header to update.
	 * @param Step $step Proposed changes from the slice.
	 * @param int $now Current database Unix timestamp.
	 *
	 * @throws JobError If the step cannot be applied to this run.
	 */
	private function apply_step( OptionTransaction $tx, RunRef $run, array &$slot, array &$header, Step $step, int $now ): void {
		if ( $step->error ) {
			++ $header['attempts'];
			$header['error'] = $this->error( $header, $step->error );
			if ( $step->kind === 'retry' && $header['attempts'] <= $header['policy']['max_retries'] ) {
				$this->queue( $header, 'retry_wait', $now + $this->delay( $header, $header['attempts'] ) );
			} else {
				$this->finish( $tx, $run, $slot, $header, 'failed', $now );
			}

			return;
		}

		$changes    = $step->changes;
		$checkpoint = OptionTransaction::encode( Pages::fields( $step->checkpoint ) );
		$changed    = $step->checkpoint !== $this->decode_fields( $header['checkpoint'] );
		$progress   = $changed || $step->processed_delta > 0;
		$yield      = $changes['yield_reason'] ?? null;
		if ( $yield !== null && ( ! is_string( $yield ) || trim( $yield ) === '' || strlen( $yield ) > 256 ) ) {
			throw new JobError( 'invalid_payload', 'The yield reason must be a short string.' );
		}
		$initializing = $header['phase'] === 'initialize' && $yield === null;
		if ( $step->kind === 'advance' && ! $progress && ! $initializing ) {
			if ( $yield === null ) {
				throw new JobError( 'no_progress', 'An unchanged step requires a yield reason.' );
			}
			if ( ++ $header['yields'] >= $header['policy']['max_yields'] ) {
				$header['error'] = $this->error( $header, new JobError( 'yield_limit', 'The run repeatedly yielded without progress.' ) );
				$this->finish( $tx, $run, $slot, $header, 'failed', $now );

				return;
			}
		}
		if ( array_key_exists( 'total', $changes ) || array_key_exists( 'accuracy', $changes ) ) {
			$total    = $changes['total'] ?? null;
			$accuracy = $changes['accuracy'] ?? null;
			if ( ! array_key_exists( 'total', $changes ) ||
			     ( $total === null ? $accuracy !== null : ! is_int( $total ) || $total < 0 || ! in_array( $accuracy, array(
					     'exact',
					     'estimated'
				     ), true ) )
			) {
				throw new JobError( 'invalid_payload', 'The total and its accuracy must agree.' );
			}
			$header['total']    = $total;
			$header['accuracy'] = $accuracy;
		}
		if ( isset( $changes['summary'] ) ) {
			$header['summary'] = OptionTransaction::encode( Pages::fields( $changes['summary'] ) );
		}

		$header['checkpoint']   = $checkpoint;
		$header['yield_reason'] = $yield;
		if ( $changed ) {
			$header['checkpoint_revision'] = $header['revision'] + 1;
		}
		if ( $step->processed_delta > PHP_INT_MAX - $header['processed'] ) {
			throw new JobError( 'invalid_payload', 'The processed count exceeds its storage limit.' );
		}
		$header['processed']    += $step->processed_delta;
		$header['heartbeat_at'] = $now;
		if ( $progress || $initializing ) {
			$header['last_progress_at'] = $now;
			$header['attempts']         = $header['yields'] = $header['crashes'] = 0;
			$header['error']            = null;
		}
		if ( $step->kind === 'complete' ) {
			$header['error'] = null;
			$this->finish( $tx, $run, $slot, $header, 'completed', $now );
		} else {
			if ( $initializing ) {
				$header['phase'] = 'process';
			}
			$due_at = $changes['due_at'] ?? $now;
			if ( ! is_int( $due_at ) ) {
				throw new JobError( 'invalid_payload', 'The due time must be an integer timestamp.' );
			}
			$this->queue( $header, 'queued', max( $now, $due_at ) );
		}

		$this->append_pages( $tx, $run, $header, $changes, $now );
	}

	/**
	 * Append findings and activity before publishing their new page bounds in the header.
	 *
	 * @param OptionTransaction $tx Active transaction.
	 * @param RunRef $run Run that owns the pages.
	 * @param array<string, mixed> $header Run header whose page bounds are updated.
	 * @param array<string, mixed> $changes Payload containing results or activity.
	 * @param int $now Database Unix timestamp assigned to new events.
	 *
	 * @throws JobError If records or activity do not meet storage limits or requirements.
	 */
	private function append_pages( OptionTransaction $tx, RunRef $run, array &$header, array $changes, int $now ): void {
		$results = $changes['results'] ?? array();
		Pages::fields( $changes, 2 * 1024 * 1024 );
		if ( ! is_array( $results ) || count( array_unique( array_merge( array_keys( $results ), array_keys( $header['results'] ) ) ) ) > 32 ) {
			throw new JobError( 'invalid_payload', 'A run supports at most 32 result collections.' );
		}
		foreach ( $results as $collection => $records ) {
			$query                                   = new ResultQuery( $collection );
			$bounds                                  = $header['results'][ $query->collection ] ?? array(
				'pages' => 0,
				'count' => 0
			);
			$header['results'][ $query->collection ] = Pages::append( $tx, $this->result( $run, $query->collection ), $bounds, $records );
		}

		$events = $changes['activity'] ?? array();
		foreach ( $events as &$event ) {
			if ( ! is_array( $event ) || ! is_string( $event['code'] ?? null ) ||
			     ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $event['code'] ) ||
			     ! in_array( $event['severity'] ?? '', array( 'info', 'warning', 'error' ), true ) ||
			     ! is_array( $event['params'] ?? array() )
			) {
				throw new JobError( 'invalid_payload', 'The activity event has an invalid format.' );
			}
			$event = array(
				'code'     => $event['code'],
				'severity' => $event['severity'],
				'params'   => $event['params'] ?? array(),
				'at'       => $now
			);
		}
		unset( $event );

		$header['activity'] = Pages::append( $tx, $this->activity( $run ), $header['activity'], $events, true );
	}

	/**
	 * Transition the run to a terminal state, release its slot, and apply retention.
	 *
	 * @param OptionTransaction $tx Active transaction holding the slot and run locks.
	 * @param RunRef $run Run reaching a terminal outcome.
	 * @param array<string, mixed> $slot Locked job slot to update.
	 * @param array<string, mixed> $header Run header to finalize.
	 * @param string $state Terminal state to publish.
	 * @param int $now Database Unix timestamp for the outcome.
	 */
	private function finish( OptionTransaction $tx, RunRef $run, array &$slot, array &$header, string $state, int $now ): void {
		$this->queue( $header, $state, null );
		$header['finished_at'] = $now;
		$slot['active']        = null;
		array_unshift( $slot['history'], $run->id );
		if ( $state === 'completed' ) {
			$slot['completed'] = $run->id;
		}

		foreach ( array_slice( $slot['history'], $header['policy']['retain_runs'] ) as $id ) {
			if ( $id === $slot['completed'] ) {
				continue;
			}
			$old        = new RunRef( $run->site, $run->key, $id );
			$old_header = $this->header( $tx, $old );
			$this->retire( $tx, $old, $slot, $old_header );
		}
		$tx->write( $this->slot( $run->key ), $slot );
		if ( $header['policy']['notify_completion'] ?? false ) {
			$this->queue_notification( $tx, $run, $header, $now );
		}
	}

	/**
	 * Save a terminal snapshot in the outbox as part of the same commit as the outcome.
	 *
	 * @param OptionTransaction $tx Transaction publishing the terminal run.
	 * @param RunRef $run Run reaching a terminal outcome.
	 * @param array<string, mixed> $header Final run header before its revision increment.
	 * @param int $now Database Unix timestamp.
	 */
	private function queue_notification( OptionTransaction $tx, RunRef $run, array $header, int $now ): void {
		++ $header['revision'];
		$status = get_object_vars( $this->snapshot( $run, $header ) );
		unset( $status['run'] );
		$tx->write( $this->notification_name( $run, $now ), array(
			'id'       => $run->id,
			'status'   => $status,
			'due_at'   => $now,
			'attempts' => 0,
			'limit'    => 1 + $header['policy']['max_retries'],
			'token'    => null,
		) );
	}

	/**
	 * Publish a notification diagnostic on a report if that report is still retained.
	 *
	 * @param OptionTransaction $tx Transaction holding the job slot.
	 * @param RunRef $run Run whose listener delivery was attempted.
	 * @param string|null $code Failure code, or null to clear an earlier diagnostic.
	 */
	private function notification_error( OptionTransaction $tx, RunRef $run, ?string $code ): void {
		$header = $tx->read( $this->name( $run ), true );
		if ( $header !== null && ! $header['cleared'] && ( $header['notification_error'] ?? null ) !== $code ) {
			$header['notification_error'] = $code;
			$this->publish( $tx, $run, $header );
		}
	}

	/**
	 * Derive the option prefix for due-ordered notification lookup.
	 *
	 * @param string $key Registered job key.
	 *
	 * @return string Notification row prefix.
	 */
	private function notification_prefix( string $key ): string {
		return self::PREFIX . 'notify_' . hash( 'sha256', $key ) . '_';
	}

	/**
	 * Encode availability in an ordered notification key, including lease expiry while claimed.
	 *
	 * @param RunRef $run Run being announced.
	 * @param int $due_at Database Unix timestamp when the notification can be claimed.
	 *
	 * @return string Exact outbox option name.
	 */
	private function notification_name( RunRef $run, int $due_at ): string {
		return $this->notification_prefix( $run->key ) . sprintf( '%019d_', $due_at ) . $run->id;
	}

	/**
	 * Hide an exact run from readers and persist the marker used by bounded cleanup.
	 *
	 * @param OptionTransaction $tx Active transaction.
	 * @param RunRef $run Terminal run being retired.
	 * @param array<string, mixed> $slot Its locked job slot, updated to unlink the run.
	 * @param array<string, mixed> $header Retained run header to mark cleared.
	 */
	private function retire( OptionTransaction $tx, RunRef $run, array &$slot, array $header ): void {
		$header['cleared'] = true;
		$slot['history']   = array_values( array_diff( $slot['history'], array( $run->id ) ) );
		if ( $slot['completed'] === $run->id ) {
			$slot['completed'] = null;
			foreach ( $slot['history'] as $id ) {
				$candidate = new RunRef( $run->site, $run->key, $id );
				if ( $this->header( $tx, $candidate )['state'] === 'completed' ) {
					$slot['completed'] = $id;
					break;
				}
			}
		}
		$tx->write( $this->name( $run ), $header );
		$tx->write( $this->retired_prefix( $run->key ) . $run->id, array() );
	}

	/**
	 * Apply a transition that releases slice ownership and invalidates the old delivery generation.
	 *
	 * @param array<string, mixed> $header Run header to update.
	 * @param string $state New waiting or terminal state.
	 * @param int|null $due_at Earliest Unix timestamp for a future delivery, null for terminal states.
	 */
	private function queue( array &$header, string $state, ?int $due_at ): void {
		$header['state']      = $state;
		$header['due_at']     = $due_at;
		$header['expires_at'] = $header['token'] = null;
		++ $header['generation'];
	}

	/**
	 * Calculate bounded exponential backoff with jitter from the captured policy.
	 *
	 * @param array<string, mixed> $header Run header containing the captured policy.
	 * @param positive-int $attempt Consecutive attempt number.
	 *
	 * @return int Delay in seconds.
	 */
	private function delay( array $header, int $attempt ): int {
		$policy = $header['policy'];
		$delay  = min( $policy['max_retry_delay'], $policy['retry_delay'] * 2 ** ( $attempt - 1 ) );

		return min( $policy['max_retry_delay'], $delay + random_int( 0, intdiv( $delay, 4 ) ) );
	}

	/**
	 * Prepare the public error record associated with the last committed checkpoint.
	 *
	 * @param array<string, mixed> $header Current header with the phase and checkpoint revision.
	 * @param JobError $error Error reported by the definition or the engine.
	 *
	 * @return array{code: string, message: string, phase: string, attempt: int, checkpoint_revision: int} Persistable error details.
	 */
	private function error( array $header, JobError $error ): array {
		return Pages::fields( array(
			'code'                => $error->reason,
			'message'             => $error->getMessage(),
			'phase'               => $header['phase'],
			'attempt'             => $header['attempts'],
			'checkpoint_revision' => $header['checkpoint_revision'],
		), 2048 );
	}

	/**
	 * Increment the snapshot revision and write the run header inside the transaction.
	 *
	 * @param OptionTransaction $tx Active transaction.
	 * @param RunRef $run Run that owns the header.
	 * @param array<string, mixed> $header Header to update and save.
	 */
	private function publish( OptionTransaction $tx, RunRef $run, array &$header ): void {
		++ $header['revision'];
		$tx->write( $this->name( $run ), $header );
	}

	/**
	 * Build a public status value from the locked header.
	 *
	 * @param RunRef $run Reference to the stored run.
	 * @param array<string, mixed> $h Internal run header.
	 *
	 * @return RunStatus Public lifecycle and progress fields.
	 */
	private function snapshot( RunRef $run, array $h ): RunStatus {
		return new RunStatus( $run, $h['state'], $h['phase'], $h['revision'], $h['processed'], $h['total'], $h['accuracy'],
			$h['started_at'], $h['last_progress_at'], $h['heartbeat_at'], $h['finished_at'], $h['slices'], $h['attempts'], $h['due_at'], $h['error'],
			$h['dispatch_error'] ?? null, $h['notification_error'] ?? null );
	}

	/**
	 * Decode the separately stored checkpoint or summary fields.
	 *
	 * @param string $json JSON-encoded field map.
	 *
	 * @return array<string, mixed> Decoded fields.
	 * @throws JsonException If the field map cannot be decoded.
	 */
	private function decode_fields( string $json ): array {
		return json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
	}

	/**
	 * Lock and load the exact run header after acquiring the job's slot lock.
	 *
	 * @param OptionTransaction $tx Active transaction with the slot locked.
	 * @param RunRef $run Run that owns the header.
	 *
	 * @return array<string, mixed> Visible run header.
	 * @throws JobError If the header is missing, cleared, or belongs to a different job key.
	 */
	private function header( OptionTransaction $tx, RunRef $run ): array {
		$header = $tx->read( $this->name( $run ), true );
		if ( $header === null || $header['key'] !== $run->key || $header['cleared'] ) {
			throw new JobError( 'missing_run', 'The job run could not be found.' );
		}

		return $header;
	}

	/**
	 * Run an operation with the slot and header locked in that order.
	 *
	 * @template T
	 * @param RunRef $run Run whose records should be locked.
	 * @param callable(OptionTransaction, array, array): T $operation Operation receiving the transaction, slot, and header.
	 *
	 * @return T The result of the operation.
	 */
	private function with_run( RunRef $run, callable $operation ): mixed {
		return $this->transaction( $run->site, function ( OptionTransaction $tx ) use ( $run, $operation ) {
			// Every operation locks the slot first. Readers cannot see a partially published step.
			$slot = $tx->read( $this->slot( $run->key ), true ) ?? self::EMPTY_SLOT;

			return $operation( $tx, $slot, $this->header( $tx, $run ) );
		} );
	}

	/**
	 * Run a storage operation against the owning site's options table and restore the previous site context.
	 *
	 * @template T
	 * @param int $site Owning WordPress site ID.
	 * @param callable(OptionTransaction): T $operation Operation to execute within the transaction.
	 * @param bool $verify Whether to verify the table's storage engine and unique option index first.
	 *
	 * @return T The result of the operation.
	 * @throws JobError If the site or storage is unavailable, or the transaction fails.
	 */
	private function transaction( int $site, callable $operation, bool $verify = false ): mixed {
		global $wpdb;

		$switched = $site !== get_current_blog_id();
		if ( $site < 1 || ( $switched && ( ! is_multisite() || ! get_site( $site ) ) ) ) {
			throw new JobError( 'site_unavailable', 'The job site is unavailable.' );
		}
		if ( $switched ) {
			switch_to_blog( $site );
		}

		try {
			$tx = new OptionTransaction( $wpdb );
			if ( $verify ) {
				$tx->verify_table();
			}

			return $tx->run( $operation );
		} catch ( mysqli_sql_exception $error ) {
			throw new JobError( 'storage_failure', 'The job database operation failed.' );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Derive the unique option name for the job's site-local slot.
	 *
	 * @param string $key Exact job key.
	 *
	 * @return string Slot option name.
	 */
	private function slot( string $key ): string {
		return self::PREFIX . 'slot_' . hash( 'sha256', $key );
	}

	/**
	 * Derive the run header key, which also prefixes all pages owned by the run.
	 *
	 * @param RunRef $run Run whose storage key is needed.
	 *
	 * @return string Run header option name.
	 */
	private function name( RunRef $run ): string {
		return self::PREFIX . 'run_' . hash( 'sha256', $run->key ) . '_' . $run->id;
	}

	/**
	 * Derive the prefix used to index retirement markers for a job key.
	 *
	 * @param string $key Exact job key.
	 *
	 * @return string Retirement marker prefix.
	 */
	private function retired_prefix( string $key ): string {
		return self::PREFIX . 'retired_' . hash( 'sha256', $key ) . '_';
	}

	/**
	 * Derive the option name prefix for pages in one result collection.
	 *
	 * @param RunRef $run Run that owns the collection.
	 * @param string $collection Exact result collection name.
	 *
	 * @return string Collection page prefix.
	 */
	private function result( RunRef $run, string $collection ): string {
		return $this->name( $run ) . '_r_' . substr( hash( 'sha256', $collection ), 0, 32 ) . '_';
	}

	/**
	 * Derive the option name prefix for a run's activity pages.
	 *
	 * @param RunRef $run Run that owns the activity.
	 *
	 * @return string Activity page prefix.
	 */
	private function activity( RunRef $run ): string {
		return $this->name( $run ) . '_a_';
	}
}
