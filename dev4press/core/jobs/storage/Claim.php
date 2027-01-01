<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\RunRef;

/**
 * Records the ownership granted to one delivery and the committed state from which its slice can start.
 *
 * OptionStore issues this receipt after acquiring a lease. Pass it back when publishing a step or releasing the
 * slice. The token and internal header stay within the engine.
 *
 * @internal
 */
final class Claim {
	/**
	 * Capture the fencing fields and inputs from a successful claim.
	 *
	 * @param RunRef $run The claimed run.
	 * @param int $generation Delivery generation accepted by the claim.
	 * @param int $revision Header revision after the claim was committed.
	 * @param string $token Opaque token identifying this owner.
	 * @param int $expires_at Unix timestamp at which the lease expires.
	 * @param array<string, mixed> $header Internal committed run header, including encoded checkpoint and summary fields.
	 */
	public function __construct(
		public readonly RunRef $run,
		public readonly int $generation,
		public readonly int $revision,
		public readonly string $token,
		public readonly int $expires_at,
		public readonly array $header
	) {
	}
}
