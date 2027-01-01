<?php

namespace Dev4Press\v57\Core\Jobs;

/** Per-invocation state and cooperative interruption check. */
final class WorkContext {
	public function __construct(
		public readonly RunRef $run,
		public readonly array $args,
		private readonly array|object $checkpoint,
		private readonly array|object $summary,
		private readonly \Closure $yield
	) {
	}

	public function checkpoint() : array|object {
		return $this->checkpoint;
	}

	public function summary() : array|object {
		return $this->summary;
	}

	public function should_yield() : bool {
		return ( $this->yield )();
	}
}
