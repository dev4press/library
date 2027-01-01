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
use mysqli_sql_exception;

/** Site-local options storage. Callers authorize public access before entering the store. */
final class OptionStore {
	private const PREFIX = 'd4p_jobs_v57_1_';
	private const EMPTY_SLOT = array( 'active' => null, 'completed' => null, 'history' => array() );

	public static function i() : self {
		static $instance;

		return $instance ??= new self();
	}

	/** Serialize starts through the slot and return the existing run if occupied. */
	public function start_or_get( int $site, string $key, array $args, Policy $policy, int $schema ) : StartResult {
		$run = new RunRef( $site, $key, wp_generate_uuid4() );
		Pages::fields( $args );
		if ( $schema < 1 ) {
			throw new JobError( 'invalid_payload', 'The job schema must be positive.' );
		}

		return $this->transaction( $site, function ( OptionTransaction $tx ) use ( $run, $args, $policy, $schema ) {
			$slot_name = $this->slot( $run->key );
			$slot = $tx->lock_slot( $slot_name, self::EMPTY_SLOT );
			if ( $slot['active'] !== null ) {
				$current = new RunRef( $run->site, $run->key, $slot['active'] );
				$header = $this->header( $tx, $current );

				return new StartResult( $current, $header['args'], false );
			}

			$now = $tx->now();
			$header = array(
				'key' => $run->key, 'schema' => $schema, 'args' => $args, 'policy' => get_object_vars( $policy ),
				'state' => 'queued', 'phase' => 'initialize', 'generation' => 1, 'revision' => 1,
				'token' => null, 'expires_at' => null, 'due_at' => $now, 'started_at' => $now,
				'last_progress_at' => null, 'heartbeat_at' => null, 'finished_at' => null,
				'checkpoint' => '{}', 'checkpoint_revision' => 1, 'summary' => '{}',
				'processed' => 0, 'total' => null, 'accuracy' => null, 'yield_reason' => null,
				'slices' => 0, 'attempts' => 0, 'yields' => 0, 'crashes' => 0, 'error' => null,
				'results' => array(), 'activity' => array( 'first' => 0, 'pages' => 0, 'count' => 0 ),
				'cleared' => false,
			);
			$slot['active'] = $run->id;
			$tx->write( $this->name( $run ), $header );
			$tx->write( $slot_name, $slot );

			return new StartResult( $run, $args, true );
		}, true );
	}

	/** Claim exactly one due delivery for the expected generation. */
	public function claim( RunRef $run, int $generation ) : ?Claim {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $generation ) {
			$now = $tx->now();
			if ( $slot['active'] !== $run->id || $header['generation'] !== $generation ||
			     ! in_array( $header['state'], array( 'queued', 'retry_wait' ), true ) || $header['due_at'] > $now ) {
				return null;
			}

			$header['state'] = 'running';
			$header['token'] = bin2hex( random_bytes( 24 ) );
			$header['expires_at'] = $now + $header['policy']['lease_seconds'];
			$header['heartbeat_at'] = $now;
			$header['due_at'] = null;
			++$header['slices'];
			++$header['revision'];
			$tx->write( $this->name( $run ), $header );

			return new Claim( $run, $generation, $header['revision'], $header['token'], $header['expires_at'], $header );
		} );
	}

	/** Publish the step and its pages together, or acknowledge a pending cancellation. */
	public function commit_step( Claim $claim, Step $step ) : RunStatus {
		$run = $claim->run;

		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $claim, $step ) {
			$now = $tx->now();
			if ( $slot['active'] !== $run->id || $header['generation'] !== $claim->generation ||
			     $header['token'] !== $claim->token || $header['expires_at'] <= $now ) {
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

	/** Release ownership with an explicit yield reason and a durable due time. */
	public function release_due( Claim $claim, string $reason, int $due_at ) : RunStatus {
		$checkpoint = json_decode( $claim->header['checkpoint'], true, 64, JSON_THROW_ON_ERROR );

		return $this->commit_step( $claim, Step::advance( $checkpoint, 0, array( 'yield_reason' => $reason, 'due_at' => $due_at ) ) );
	}

	/** Cancel waiting work immediately, or ask the active owner to stop. */
	public function request_cancel( RunRef $run ) : RunStatus {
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

	/** Fence an expired owner before resuming replay-safe work or finalizing. */
	public function recover_expired( RunRef $run ) : RunStatus {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run ) {
			$now = $tx->now();
			if ( ! in_array( $header['state'], array( 'running', 'cancelling' ), true ) || $header['expires_at'] > $now ) {
				return $this->snapshot( $run, $header );
			}

			if ( $header['state'] === 'cancelling' ) {
				$this->finish( $tx, $run, $slot, $header, 'cancelled', $now );
			} else {
				++$header['crashes'];
				$error = new JobError( 'lease_expired', 'The previous slice lost its lease.' );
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

	/** Read status for the active run, or the most recent retained terminal run. */
	public function current( int $site, string $key ) : ?RunStatus {
		return $this->transaction( $site, function ( OptionTransaction $tx ) use ( $site, $key ) {
			$slot = $tx->read( $this->slot( $key ), true ) ?? self::EMPTY_SLOT;
			$id = $slot['active'] ?? $slot['history'][0] ?? null;
			if ( $id === null ) {
				return null;
			}

			$run = new RunRef( $site, $key, $id );

			return $this->snapshot( $run, $this->header( $tx, $run ) );
		} );
	}

	public function status( RunRef $run ) : RunStatus {
		return $this->with_run( $run, fn ( OptionTransaction $tx, array $slot, array $header ) => $this->snapshot( $run, $header ) );
	}

	/** Return durable delivery intent for recovery, without exposing an ownership token. */
	public function delivery_state( RunRef $run ) : array {
		return $this->with_run( $run, fn ( OptionTransaction $tx, array $slot, array $header ) => array_intersect_key(
			$header, array_flip( array( 'generation', 'state', 'due_at', 'expires_at' ) )
		) );
	}

	/** Read a header and one page of activity from the same committed revision. */
	public function read_report( RunRef $run, int $after = 0 ) : Report {
		if ( $after < 0 ) {
			throw new \InvalidArgumentException( 'Invalid activity cursor.' );
		}

		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $after ) {
			$bounds = $header['activity'];
			$events = array();
			$truncated = false;
			for ( $page = $bounds['first']; $page < $bounds['pages']; ++$page ) {
				$items = $tx->read( $this->activity( $run ) . $page ) ?? array();
				if ( $page === $bounds['first'] && $items ) {
					$truncated = $after < $items[0]['sequence'] - 1;
				}
				$events = array_values( array_filter( $items, static fn ( array $event ) => $event['sequence'] > $after ) );
				if ( $events ) {
					break;
				}
			}
			$next = $events ? end( $events )['sequence'] : min( $after, $bounds['count'] );

			$status = $this->snapshot( $run, $header );
			$actions = $status->terminal() ? array( 'clear' ) : array();
			if ( $slot['active'] === null ) {
				$actions[] = 'start';
			} elseif ( $slot['active'] === $run->id && $header['state'] !== 'cancelling' ) {
				$actions[] = 'cancel';
			}

			return new Report( $status, $actions, $this->decode_fields( $header['summary'] ),
				$events, $next, $next < $bounds['count'], $truncated );
		} );
	}

	/** Fetch a directly addressed result page without loading the other pages. */
	public function read_results( RunRef $run, ResultQuery $query ) : ResultPage {
		return $this->with_run( $run, function ( OptionTransaction $tx, array $slot, array $header ) use ( $run, $query ) {
			$bounds = $header['results'][ $query->collection ] ?? array( 'pages' => 0, 'count' => 0 );
			$records = $query->page < $bounds['pages'] ?
				$tx->read( $this->result( $run, $query->collection ) . $query->page ) : array();

			return new ResultPage( $query, $records ?? array(), $bounds['pages'], $bounds['count'] );
		} );
	}

	/** Make only the identified terminal run unavailable, then purge in restartable batches. */
	public function clear_terminal( RunRef $run ) : void {
		$this->transaction( $run->site, function ( OptionTransaction $tx ) use ( $run ) {
			$slot = $tx->read( $this->slot( $run->key ), true ) ?? self::EMPTY_SLOT;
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

	/** Purge one bounded batch. Return whether this retired run has no pages left. */
	public function purge_retired( RunRef $run ) : bool {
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

	/** Process one retired run for a registered job key per call. */
	public function collect_retired( int $site, string $key ) : void {
		$prefix = $this->retired_prefix( $key );
		$name = $this->transaction( $site, fn ( OptionTransaction $tx ) => $tx->first_name( $prefix ) );
		if ( $name !== null ) {
			$this->purge_retired( new RunRef( $site, $key, substr( $name, strlen( $prefix ) ) ) );
		}
	}

	private function apply_step( OptionTransaction $tx, RunRef $run, array &$slot, array &$header, Step $step, int $now ) : void {
		if ( $step->error ) {
			++$header['attempts'];
			$header['error'] = $this->error( $header, $step->error );
			if ( $step->kind === 'retry' && $header['attempts'] <= $header['policy']['max_retries'] ) {
				$this->queue( $header, 'retry_wait', $now + $this->delay( $header, $header['attempts'] ) );
			} else {
				$this->finish( $tx, $run, $slot, $header, 'failed', $now );
			}

			return;
		}

		$changes = $step->changes;
		$checkpoint = OptionTransaction::encode( Pages::fields( $step->checkpoint ) );
		$changed = $step->checkpoint !== $this->decode_fields( $header['checkpoint'] );
		$progress = $changed || $step->processed_delta > 0;
		$yield = $changes['yield_reason'] ?? null;
		if ( $yield !== null && ( ! is_string( $yield ) || trim( $yield ) === '' || strlen( $yield ) > 256 ) ) {
			throw new JobError( 'invalid_payload', 'The yield reason must be a short string.' );
		}
		$initializing = $header['phase'] === 'initialize' && $yield === null;
		if ( $step->kind === 'advance' && ! $progress && ! $initializing ) {
			if ( $yield === null ) {
				throw new JobError( 'no_progress', 'An unchanged step requires a yield reason.' );
			}
			if ( ++$header['yields'] >= $header['policy']['max_yields'] ) {
				$header['error'] = $this->error( $header, new JobError( 'yield_limit', 'The run repeatedly yielded without progress.' ) );
				$this->finish( $tx, $run, $slot, $header, 'failed', $now );

				return;
			}
		}
		if ( array_key_exists( 'total', $changes ) || array_key_exists( 'accuracy', $changes ) ) {
			$total = $changes['total'] ?? null;
			$accuracy = $changes['accuracy'] ?? null;
			if ( ! array_key_exists( 'total', $changes ) ||
			     ( $total === null ? $accuracy !== null : ! is_int( $total ) || $total < 0 || ! in_array( $accuracy, array( 'exact', 'estimated' ), true ) ) ) {
				throw new JobError( 'invalid_payload', 'The total and its accuracy must agree.' );
			}
			$header['total'] = $total;
			$header['accuracy'] = $accuracy;
		}
		if ( isset( $changes['summary'] ) ) {
			$header['summary'] = OptionTransaction::encode( Pages::fields( $changes['summary'] ) );
		}

		$header['checkpoint'] = $checkpoint;
		$header['yield_reason'] = $yield;
		if ( $changed ) {
			$header['checkpoint_revision'] = $header['revision'] + 1;
		}
		if ( $step->processed_delta > PHP_INT_MAX - $header['processed'] ) {
			throw new JobError( 'invalid_payload', 'The processed count exceeds its storage limit.' );
		}
		$header['processed'] += $step->processed_delta;
		$header['heartbeat_at'] = $now;
		if ( $progress || $initializing ) {
			$header['last_progress_at'] = $now;
			$header['attempts'] = $header['yields'] = $header['crashes'] = 0;
			$header['error'] = null;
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

	private function append_pages( OptionTransaction $tx, RunRef $run, array &$header, array $changes, int $now ) : void {
		$results = $changes['results'] ?? array();
		Pages::fields( $changes, 2 * 1024 * 1024 );
		if ( ! is_array( $results ) || count( array_unique( array_merge( array_keys( $results ), array_keys( $header['results'] ) ) ) ) > 32 ) {
			throw new JobError( 'invalid_payload', 'A run supports at most 32 result collections.' );
		}
		foreach ( $results as $collection => $records ) {
			$query = new ResultQuery( $collection );
			$bounds = $header['results'][ $query->collection ] ?? array( 'pages' => 0, 'count' => 0 );
			$header['results'][ $query->collection ] = Pages::append( $tx, $this->result( $run, $query->collection ), $bounds, $records );
		}

		$events = $changes['activity'] ?? array();
		foreach ( $events as &$event ) {
			if ( ! is_array( $event ) || ! is_string( $event['code'] ?? null ) ||
			     ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $event['code'] ) ||
			     ! in_array( $event['severity'] ?? '', array( 'info', 'warning', 'error' ), true ) ||
			     ! is_array( $event['params'] ?? array() ) ) {
				throw new JobError( 'invalid_payload', 'The activity event has an invalid format.' );
			}
			$event = array( 'code' => $event['code'], 'severity' => $event['severity'], 'params' => $event['params'] ?? array(), 'at' => $now );
		}
		unset( $event );

		$header['activity'] = Pages::append( $tx, $this->activity( $run ), $header['activity'], $events, true );
	}

	private function finish( OptionTransaction $tx, RunRef $run, array &$slot, array &$header, string $state, int $now ) : void {
		$this->queue( $header, $state, null );
		$header['finished_at'] = $now;
		$slot['active'] = null;
		array_unshift( $slot['history'], $run->id );
		if ( $state === 'completed' ) {
			$slot['completed'] = $run->id;
		}

		foreach ( array_slice( $slot['history'], $header['policy']['retain_runs'] ) as $id ) {
			if ( $id === $slot['completed'] ) {
				continue;
			}
			$old = new RunRef( $run->site, $run->key, $id );
			$old_header = $this->header( $tx, $old );
			$this->retire( $tx, $old, $slot, $old_header );
		}
		$tx->write( $this->slot( $run->key ), $slot );
	}

	private function retire( OptionTransaction $tx, RunRef $run, array &$slot, array $header ) : void {
		$header['cleared'] = true;
		$slot['history'] = array_values( array_diff( $slot['history'], array( $run->id ) ) );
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

	private function queue( array &$header, string $state, ?int $due_at ) : void {
		$header['state'] = $state;
		$header['due_at'] = $due_at;
		$header['expires_at'] = $header['token'] = null;
		++$header['generation'];
	}

	private function delay( array $header, int $attempt ) : int {
		$policy = $header['policy'];
		$delay = min( $policy['max_retry_delay'], $policy['retry_delay'] * 2 ** ( $attempt - 1 ) );

		return min( $policy['max_retry_delay'], $delay + random_int( 0, intdiv( $delay, 4 ) ) );
	}

	private function error( array $header, JobError $error ) : array {
		return Pages::fields( array(
			'code' => $error->reason, 'message' => $error->getMessage(), 'phase' => $header['phase'],
			'attempt' => $header['attempts'], 'checkpoint_revision' => $header['checkpoint_revision'],
		), 2048 );
	}

	private function publish( OptionTransaction $tx, RunRef $run, array &$header ) : void {
		++$header['revision'];
		$tx->write( $this->name( $run ), $header );
	}

	private function snapshot( RunRef $run, array $h ) : RunStatus {
		return new RunStatus( $run, $h['state'], $h['phase'], $h['revision'], $h['processed'], $h['total'], $h['accuracy'],
			$h['started_at'], $h['last_progress_at'], $h['heartbeat_at'], $h['finished_at'], $h['slices'], $h['attempts'], $h['due_at'], $h['error'] );
	}

	private function decode_fields( string $json ) : array {
		return json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
	}

	private function header( OptionTransaction $tx, RunRef $run ) : array {
		$header = $tx->read( $this->name( $run ), true );
		if ( $header === null || $header['key'] !== $run->key || $header['cleared'] ) {
			throw new JobError( 'missing_run', 'The job run could not be found.' );
		}

		return $header;
	}

	private function with_run( RunRef $run, callable $operation ) : mixed {
		return $this->transaction( $run->site, function ( OptionTransaction $tx ) use ( $run, $operation ) {
			// Every operation locks the slot first. Readers cannot see a partially published step.
			$slot = $tx->read( $this->slot( $run->key ), true ) ?? self::EMPTY_SLOT;

			return $operation( $tx, $slot, $this->header( $tx, $run ) );
		} );
	}

	private function transaction( int $site, callable $operation, bool $verify = false ) : mixed {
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

	private function slot( string $key ) : string {
		return self::PREFIX . 'slot_' . hash( 'sha256', $key );
	}

	private function name( RunRef $run ) : string {
		return self::PREFIX . 'run_' . hash( 'sha256', $run->key ) . '_' . $run->id;
	}

	private function retired_prefix( string $key ) : string {
		return self::PREFIX . 'retired_' . hash( 'sha256', $key ) . '_';
	}

	private function result( RunRef $run, string $collection ) : string {
		return $this->name( $run ) . '_r_' . substr( hash( 'sha256', $collection ), 0, 32 ) . '_';
	}

	private function activity( RunRef $run ) : string {
		return $this->name( $run ) . '_a_';
	}
}
