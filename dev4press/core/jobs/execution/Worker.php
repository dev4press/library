<?php

namespace Dev4Press\v57\Core\Jobs\Execution;

use Dev4Press\v57\Core\Jobs\Definition;
use Dev4Press\v57\Core\Jobs\Dispatch\Delivery;
use Dev4Press\v57\Core\Jobs\JobError;
use Dev4Press\v57\Core\Jobs\Jobs;
use Dev4Press\v57\Core\Jobs\Policy;
use Dev4Press\v57\Core\Jobs\StartContext;
use Dev4Press\v57\Core\Jobs\Step;
use Dev4Press\v57\Core\Jobs\Storage\Claim;
use Dev4Press\v57\Core\Jobs\Storage\OptionStore;
use Dev4Press\v57\Core\Jobs\WorkContext;
use InvalidArgumentException;
use Throwable;
use TypeError;

/**
 * Runs one claimed slice outside the store transaction and publishes its accepted outcome.
 *
 * Cron and Ajax both use this entry point. The store remains the authority on ownership.
 *
 * @internal
 */
final class Worker {
	/** @return self The request-local worker. */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Handle one delivery on the site where the definition was registered.
	 *
	 * @param Delivery $delivery A continuation received from a trusted transport.
	 */
	public function handle( Delivery $delivery ): void {
		$run = $delivery->run;
		if ( $run->site !== get_current_blog_id() ) {
			return;
		}

		$store = OptionStore::i();
		try {
			$definition = Jobs::i()->definition( $run->key );
			$claim      = $store->claim( $run, $delivery->generation );
			if ( $claim === null ) {
				return;
			}

			try {
				wp_raise_memory_limit( 'admin' );
				$policy = new Policy( ...$claim->header['policy'] );
				$budget = new Budget( $policy, $claim->expires_at - $claim->header['heartbeat_at'] );
			} catch ( Throwable ) {
				$store->commit_step( $claim, Step::fail( new JobError( 'worker_setup_failed', 'The worker could not prepare the slice.' ) ) );

				return;
			}
			$reason = $budget->yield_reason();
			if ( $reason === null && ! $store->can_work( $claim ) ) {
				$reason = 'ownership_ended';
			}
			if ( $reason !== null ) {
				$status = $store->release_due( $claim, $reason, time() + 1 );
			} else {
				$step = $this->work( $definition, $claim, $policy, $budget );
				try {
					$status = $store->commit_step( $claim, $step );
				} catch ( JobError|InvalidArgumentException|TypeError $error ) {
					if (
						$error instanceof JobError && ! in_array( $error->reason, array(
							'invalid_payload',
							'no_progress'
						), true )
					) {
						throw $error;
					}
					$status = $store->commit_step( $claim, Step::fail( new JobError( 'invalid_step', 'The job returned an invalid step.' ) ) );
				}
			}

			if ( ! $status->terminal() ) {
				Recovery::i()->dispatch( $run );
			}
		} catch ( JobError $error ) {
			if ( ! in_array( $error->reason, array( 'missing_run', 'stale_claim', 'unknown_job' ), true ) ) {
				// Due intent or the lease remains durable. Recovery reconciles state before scheduling again.
				error_log( 'Dev4Press jobs worker ' . $run->id . ': ' . $error->reason );
			}
		} catch ( Throwable ) {
			error_log( 'Dev4Press jobs worker ' . $run->id . ': worker_failure' );
		}
	}

	/**
	 * Execute the definition callback and translate unexpected failures into a safe outcome.
	 *
	 * @param Definition $definition Registered job implementation.
	 * @param Claim $claim Committed slice ownership and input fields.
	 * @param Policy $policy Settings captured for the run.
	 * @param Budget $budget Current slice budget.
	 *
	 * @return Step Proposed work outcome.
	 * @throws JobError If checking the lease fails at the storage boundary.
	 */
	private function work( Definition $definition, Claim $claim, Policy $policy, Budget $budget ): Step {
		$header      = $claim->header;
		$phase       = $header['phase'];
		$store_error = null;
		$reason      = static function () use ( $budget, $claim, &$store_error ): ?string {
			try {
				return $budget->yield_reason() ?? ( OptionStore::i()->can_work( $claim ) ? null : 'ownership_ended' );
			} catch ( JobError $error ) {
				$store_error = $error;

				return 'storage_unavailable';
			}
		};

		try {
			if ( $phase === 'initialize' ) {
				if ( $header['schema'] !== $definition->schema() ) {
					throw new JobError( 'incompatible_schema', 'Start a new run to use the current job definition.' );
				}
				$step = $definition->initialize( new StartContext( $claim->run, $header['args'] ) );
			} else {
				$checkpoint = json_decode( $header['checkpoint'], true, 64, JSON_THROW_ON_ERROR );
				$summary    = json_decode( $header['summary'], true, 64, JSON_THROW_ON_ERROR );
				$step       = $definition->process( new WorkContext(
					$claim->run,
					$header['args'],
					$definition->hydrate_checkpoint( $checkpoint, $header['schema'] ),
					$definition->hydrate_summary( $summary, $header['schema'] ),
					static fn(): bool => $reason() !== null,
					$policy->batch_size,
					$policy->max_units,
					$reason
				) );
			}

			if ( $step->processed_delta > $policy->max_units ) {
				$step = Step::fail( new JobError( 'unit_limit', 'The slice exceeded the configured maximum units.' ) );
			}
		} catch ( JobError $error ) {
			$step = Step::fail( $error );
		} catch ( Throwable ) {
			$code = $phase === 'initialize' ? 'initialize_failed' : 'process_failed';
			$step = Step::fail( new JobError( $code, 'The job stopped after an unexpected error.' ) );
		}

		if ( $store_error !== null ) {
			throw $store_error;
		}

		return $step;
	}
}
