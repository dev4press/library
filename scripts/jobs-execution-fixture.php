<?php

use Dev4Press\v57\Core\Jobs\Definition;
use Dev4Press\v57\Core\Jobs\JobError;
use Dev4Press\v57\Core\Jobs\PanelSpec;
use Dev4Press\v57\Core\Jobs\Policy;
use Dev4Press\v57\Core\Jobs\StartContext;
use Dev4Press\v57\Core\Jobs\Step;
use Dev4Press\v57\Core\Jobs\WorkContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Definition::class ) ) {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
}

/**
 * Two-slice job used by the WP-CLI execution acceptance test.
 *
 * @internal
 */
final class Dev4Press_Jobs_Execution_Fixture extends Definition {
	/**
	 * Configure an isolated fixture key and transport.
	 *
	 * @param string $key Unique test registration key.
	 * @param string $delivery WordPress delivery transport.
	 */
	public function __construct( private readonly string $key, private readonly string $delivery = 'cron' ) {
	}

	/** @return string The test job key. */
	public function key(): string {
		return $this->key;
	}

	/** @return PanelSpec Management capabilities for the test operator. */
	public function panel(): PanelSpec {
		return new PanelSpec( 'Execution fixture', 'manage_options', 'manage_options' );
	}

	/** @return Policy Replay-safe job with short, bounded retry and notice settings. */
	public function policy(): Policy {
		return new Policy( max_retries: 1, retry_delay: 1, max_retry_delay: 1, replay_safe: true, delivery: $this->delivery, notify_completion: true );
	}

	/**
	 * Start at the first unit unless the test child exits before committing.
	 *
	 * @param StartContext $start Captured arguments and run identity.
	 * @return Step Initial checkpoint.
	 */
	public function initialize( StartContext $start ): Step {
		if ( defined( 'WP_CLI' ) && defined( 'D4P_JOBS_TEST_CRASH_CLAIM' ) ) {
			exit( 17 );
		}

		return Step::advance( array( 'next' => 1 ), 0, array( 'total' => 1, 'accuracy' => 'exact' ) );
	}

	/**
	 * Commit one finding, or simulate a transient or unexpected failure.
	 *
	 * @param WorkContext $work Committed checkpoint and test arguments.
	 * @return Step Proposed outcome of the processing slice.
	 */
	public function process( WorkContext $work ): Step {
		$checkpoint = $work->checkpoint();
		$reason = $work->yield_reason();
		if ( $reason !== null ) {
			return Step::advance( $checkpoint, 0, array( 'yield_reason' => $reason ) );
		}
		if ( ( $work->args['scenario'] ?? null ) === 'retry' ) {
			return Step::retry( new JobError( 'fixture_temporary', 'Simulated temporary failure.' ) );
		}
		if ( ( $work->args['scenario'] ?? null ) === 'exception' ) {
			throw new RuntimeException( 'Fixture callback exception.' );
		}

		return Step::complete( array( 'next' => 2 ), 1, array(
			'results' => array( 'findings' => array( array( 'id' => $checkpoint['next'] ) ) ),
		) );
	}
}
