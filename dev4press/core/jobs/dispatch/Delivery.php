<?php

namespace Dev4Press\v57\Core\Jobs\Dispatch;

use Dev4Press\v57\Core\Jobs\RunRef;
use InvalidArgumentException;

/**
 * Identifies a stored continuation shared by the Cron and Ajax transports.
 *
 * The generation fences duplicate or delayed deliveries at the store.
 *
 * @internal
 */
final class Delivery {
	/** Protocol identifier included in scheduled arguments and signed requests. */
	public const PROTOCOL = 'd4p-jobs-v57-1';

	/**
	 * Construct a delivery from the run's committed intent.
	 *
	 * @param RunRef $run Exact run to wake.
	 * @param int $generation Expected claim generation.
	 * @param int $due_at Earliest Unix timestamp for the delivery.
	 *
	 * @throws InvalidArgumentException If the generation or due time is invalid.
	 */
	public function __construct(
		public readonly RunRef $run,
		public readonly int $generation,
		public readonly int $due_at
	) {
		if ( $generation < 1 || $due_at < 1 ) {
			throw new InvalidArgumentException( 'Invalid job delivery.' );
		}
	}

	/**
	 * Encode the canonical ordered transport arguments.
	 *
	 * @return array{string, int, string, string, int, int} Protocol, site, key, UUID, generation, and due time.
	 */
	public function args(): array {
		return array(
			self::PROTOCOL,
			$this->run->site,
			$this->run->key,
			$this->run->id,
			$this->generation,
			$this->due_at
		);
	}

	/**
	 * Validate the protocol and decode the transport arguments.
	 *
	 * @param array<mixed> $args Transport arguments in canonical order.
	 *
	 * @return self The validated delivery.
	 * @throws InvalidArgumentException If the arguments are invalid.
	 */
	public static function from_args( array $args ): self {
		if ( ! array_is_list( $args ) || count( $args ) !== 6 || $args[0] !== self::PROTOCOL ||
		     ! is_int( $args[1] ) || ! is_string( $args[2] ) || ! is_string( $args[3] ) ||
		     ! is_int( $args[4] ) || ! is_int( $args[5] )
		) {
			throw new InvalidArgumentException( 'Invalid job delivery arguments.' );
		}

		return new self( new RunRef( $args[1], $args[2], $args[3] ), $args[4], $args[5] );
	}
}
