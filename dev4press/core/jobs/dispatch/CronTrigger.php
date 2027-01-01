<?php

namespace Dev4Press\v57\Core\Jobs\Dispatch;

use Dev4Press\v57\Core\Jobs\Execution\Worker;
use InvalidArgumentException;

/**
 * Schedules run-specific WordPress Cron events and hands due events to the shared worker.
 *
 * @internal
 */
final class CronTrigger {
	/** WordPress hook for a scheduled delivery. */
	public const HOOK = 'dev4press_v57_jobs_deliver';

	/** Register the transport callback once per request. */
	private function __construct() {
		add_action( self::HOOK, array( $this, 'receive' ), 10, 6 );
	}

	/** @return self The request-local Cron transport. */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Schedule one event for the stored delivery identity.
	 *
	 * @param Delivery $delivery Committed continuation to schedule on its owning site.
	 *
	 * @return DispatchResult Whether WordPress accepted or already stored the event.
	 */
	public function dispatch( Delivery $delivery ): DispatchResult {
		$args = $delivery->args();
		if ( wp_next_scheduled( self::HOOK, $args ) ) {
			return new DispatchResult();
		}

		$result = wp_schedule_single_event( $delivery->due_at, self::HOOK, $args, true );
		if ( $result === true || wp_next_scheduled( self::HOOK, $args ) ) {
			return new DispatchResult();
		}

		return new DispatchResult( 'cron_schedule_failed' );
	}

	/**
	 * Decode a Cron event and run its slice on the owning site.
	 *
	 * @param mixed ...$args Stored WordPress event arguments.
	 */
	public function receive( mixed ...$args ): void {
		try {
			$delivery = Delivery::from_args( $args );
		} catch ( InvalidArgumentException ) {
			return;
		}

		Worker::i()->handle( $delivery );
	}
}
