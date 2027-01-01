<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\RunRef;

/** Internal ownership receipt and the committed inputs to a slice. */
final class Claim {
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
