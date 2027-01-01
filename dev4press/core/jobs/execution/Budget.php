<?php

namespace Dev4Press\v57\Core\Jobs\Execution;

use Dev4Press\v57\Core\Jobs\Policy;

/**
 * Tracks the earliest time and memory boundary at which a slice should yield.
 *
 * Uses a monotonic clock after accounting for PHP request time already spent.
 *
 * @internal
 */
final class Budget {
	/** Monotonic deadline for starting a new unit. */
	private readonly float $deadline;

	/** Allocation threshold in bytes, or null when PHP memory is unlimited. */
	private readonly ?int $memory_threshold;

	/**
	 * Capture the effective PHP limits after the permitted memory increase.
	 *
	 * @param Policy $policy Settings captured by the run.
	 * @param float $lease_remaining Seconds available on the current lease.
	 */
	public function __construct( Policy $policy, float $lease_remaining ) {
		$php_limit = ini_get( 'max_execution_time' );
		if ( $php_limit === false || ! preg_match( '/^\d+$/D', $php_limit ) ) {
			$ceiling = 30;
		} else {
			$php_limit = (int) $php_limit;
			$ceiling   = $php_limit === 0 ? 120 : $php_limit * 0.8;
		}
		$used           = max( 0, microtime( true ) - ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) );
		$remaining      = min( $policy->slice_seconds, $ceiling - $used - $policy->save_reserve, $lease_remaining - $policy->save_reserve );
		$this->deadline = hrtime( true ) / 1e9 + $remaining;

		$memory                 = self::memory_bytes( ini_get( 'memory_limit' ) );
		$this->memory_threshold = $memory === null ? null : $memory - min( intdiv( $memory, 10 ), 8 * 1024 * 1024 );
	}

	/** @return bool Whether the slice can start another unit. */
	public function can_start_unit(): bool {
		return $this->yield_reason() === null;
	}

	/** @return float Nonnegative time left for work in seconds. */
	public function remaining_seconds(): float {
		return max( 0, $this->deadline - hrtime( true ) / 1e9 );
	}

	/** @return string|null Stable yield reason, or null while work can continue. */
	public function yield_reason(): ?string {
		if ( $this->remaining_seconds() <= 0 ) {
			return 'time_budget';
		}
		if ( $this->memory_threshold !== null && memory_get_usage( true ) >= $this->memory_threshold ) {
			return 'memory_budget';
		}

		return null;
	}

	/**
	 * Parse PHP's effective memory limit, including bare bytes and binary suffixes.
	 *
	 * @param string|false $value Effective ini value.
	 *
	 * @return int|null Positive limit in bytes, or null for an unlimited setting.
	 */
	public static function memory_bytes( string|false $value ): ?int {
		$value = trim( (string) $value );
		if ( $value === '-1' ) {
			return null;
		}
		if ( ! preg_match( '/^(\d+)\s*([KMG]?)$/iD', $value, $parts ) ) {
			return 128 * 1024 * 1024;
		}

		$scale = array( '' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3 );
		$bytes = (float) $parts[1] * $scale[ strtoupper( $parts[2] ) ];

		return $bytes >= PHP_INT_MAX ? PHP_INT_MAX : (int) $bytes;
	}
}
