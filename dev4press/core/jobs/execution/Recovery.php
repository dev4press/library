<?php

namespace Dev4Press\v57\Core\Jobs\Execution;

use Dev4Press\v57\Core\Jobs\Dispatch\AjaxTrigger;
use Dev4Press\v57\Core\Jobs\Dispatch\CronTrigger;
use Dev4Press\v57\Core\Jobs\Dispatch\Delivery;
use Dev4Press\v57\Core\Jobs\Dispatch\DispatchResult;
use Dev4Press\v57\Core\Jobs\JobError;
use Dev4Press\v57\Core\Jobs\Jobs;
use Dev4Press\v57\Core\Jobs\RunRef;
use Dev4Press\v57\Core\Jobs\Storage\OptionStore;
use Throwable;

/**
 * Schedules durable continuations, recovers expired claims, and drains terminal notifications.
 *
 * The recovery event is site-local and runs independently of the admin panel.
 *
 * @internal
 */
final class Recovery {
	/** Periodic site recovery hook. */
	public const HOOK = 'dev4press_v57_jobs_recover';

	/** Terminal notification hook carrying the committed RunStatus. */
	public const FINISHED = 'dev4press_v57_jobs_finished';

	/** WordPress recurrence for recovery. */
	private const INTERVAL = 'dev4press_v57_jobs_minute';

	/** Non-autoloaded WordPress option for the site-local round-robin cursor. */
	private const CURSOR = 'd4p_jobs_v57_1_recovery_cursor';

	/** Maximum registered job slots to visit on one recovery tick. */
	private const BATCH = 12;

	/** Register both delivery transports and the periodic recovery event once. */
	private function __construct() {
		CronTrigger::i();
		AjaxTrigger::i();
		add_filter( 'cron_schedules', array( $this, 'schedules' ) );
		add_action( self::HOOK, array( $this, 'tick' ) );
	}

	/** @return self The request-local recovery service. */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Register the one-minute WordPress Cron recurrence.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Known recurrences.
	 *
	 * @return array<string, array{interval: int, display: string}> Recurrences including jobs recovery.
	 */
	public function schedules( array $schedules ): array {
		$schedules[ self::INTERVAL ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Background jobs recovery', 'd4plib' )
		);

		return $schedules;
	}

	/**
	 * Ensure this site has a recovery event for its registered definitions.
	 *
	 * @return bool Whether the site has an accepted recovery schedule.
	 */
	public function ensure_scheduled(): bool {
		try {
			if ( wp_next_scheduled( self::HOOK ) ) {
				return true;
			}

			$next   = ( intdiv( time(), MINUTE_IN_SECONDS ) + 1 ) * MINUTE_IN_SECONDS;
			$result = wp_schedule_event( $next, self::INTERVAL, self::HOOK, array(), true );

			return $result === true || (bool) wp_next_scheduled( self::HOOK );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Send a wake-up only for a committed generation that is still waiting.
	 *
	 * @param RunRef $run Run with a possible continuation on the current site.
	 * @param bool $recover Whether to use Cron to recover a potentially lost Ajax request.
	 */
	public function dispatch( RunRef $run, bool $recover = false ): void {
		if ( $run->site !== get_current_blog_id() ) {
			return;
		}

		$store = OptionStore::i();
		try {
			$state = $store->delivery_state( $run );
			if ( $state['due_at'] === null ) {
				return;
			}

			$recovery_scheduled = $recover || $this->ensure_scheduled();
			$delivery           = new Delivery( $run, $state['generation'], $state['due_at'] );
			try {
				$use_ajax = ! $recover && $state['transport'] === 'ajax' && $delivery->due_at <= time();
				$result   = $use_ajax ? AjaxTrigger::i()->dispatch( $delivery ) : CronTrigger::i()->dispatch( $delivery );
			} catch ( Throwable ) {
				$result = new DispatchResult( 'dispatch_exception' );
			}

			$error = $result->error ?? ( $recovery_scheduled ? null : 'recovery_schedule_failed' );
			if ( $error !== null ) {
				$store->record_dispatch_error( $run, $delivery->generation, $error );
			}
		} catch ( JobError $error ) {
			if ( $error->reason !== 'missing_run' ) {
				error_log( 'Dev4Press jobs dispatch ' . $run->id . ': ' . $error->reason );
			}
		}
	}

	/**
	 * Inspect a bounded, rotating window of registered job slots on the current site.
	 *
	 * Advance the cursor before invoking a listener so that a crashing listener cannot starve other jobs.
	 */
	public function tick(): void {
		$keys = Jobs::i()->registered_keys();
		if ( ! $keys ) {
			return;
		}

		sort( $keys, SORT_STRING );
		$cursor   = (string) get_option( self::CURSOR, '' );
		$next     = array_values( array_filter( $keys, static fn( string $key ): bool => strcmp( $key, $cursor ) > 0 ) );
		$window   = array_slice( array_merge( $next, array_slice( $keys, 0, count( $keys ) - count( $next ) ) ), 0, self::BATCH );
		$site     = get_current_blog_id();
		$store    = OptionStore::i();
		$deadline = hrtime( true ) + 5_000_000_000;
		foreach ( $window as $key ) {
			update_option( self::CURSOR, $key, false );
			try {
				$status = $store->current( $site, $key );
				if ( $status !== null && ! $status->terminal() ) {
					if ( $status->state === 'running' || $status->state === 'cancelling' ) {
						$store->recover_expired( $status->run );
					}
					$this->dispatch( $status->run, true );
				}
				$store->collect_retired( $site, $key );
				$this->notify( $site, $key );
			} catch ( Throwable $error ) {
				if ( ! $error instanceof JobError || $error->reason !== 'missing_run' ) {
					error_log( 'Dev4Press jobs recovery ' . $key . ': ' . ( $error instanceof JobError ? $error->reason : 'recovery_failure' ) );
				}
			}

			if ( hrtime( true ) >= $deadline ) {
				break;
			}
		}
	}

	/**
	 * Deliver one committed notification outside the store transaction.
	 *
	 * @param int $site Current WordPress site ID.
	 * @param string $key Registered job key.
	 */
	private function notify( int $site, string $key ): void {
		$store  = OptionStore::i();
		$notice = $store->claim_notification( $site, $key );
		if ( $notice === null ) {
			return;
		}

		$success = true;
		try {
			do_action( self::FINISHED, $notice->status );
		} catch ( Throwable ) {
			$success = false;
		}

		$store->finish_notification( $notice, $success );
	}
}
