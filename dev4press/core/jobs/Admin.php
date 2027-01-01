<?php

namespace Dev4Press\v57\Core\Jobs;

use Dev4Press\v57\Core\Quick\Request;
use InvalidArgumentException;

/**
 * Handles authenticated status and management requests from the shared admin panel.
 *
 * The browser identifies a job and, where needed, a run on the current site. Jobs checks
 * viewing and management capabilities before accessing storage.
 *
 * @internal
 */
final class Admin {
	/** Versioned prefix for the panel's WordPress Ajax actions. */
	private const PREFIX = 'dev4press_v57_jobs_panel_';

	/** Operations exposed to logged-in users. */
	private const OPERATIONS = array( 'status', 'start', 'cancel', 'clear' );

	/** Register one WordPress action per operation and a typed response for expired sessions. */
	private function __construct() {
		foreach ( self::OPERATIONS as $operation ) {
			add_action( 'wp_ajax_' . self::PREFIX . $operation, fn() => $this->receive( $operation ) );
			add_action( 'wp_ajax_nopriv_' . self::PREFIX . $operation, array( $this, 'signed_out' ) );
		}
	}

	/** @return self Request-local handler. */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Generate operation-specific credentials for this job and site.
	 *
	 * @param string $key Registered job key.
	 * @return array<string, array{action: string, nonce: string}> Request credentials by operation.
	 */
	public static function credentials( string $key ): array {
		$credentials = array();

		foreach ( self::OPERATIONS as $operation ) {
			$credentials[ $operation ] = array(
				'action' => self::PREFIX . $operation,
				'nonce'  => wp_create_nonce( self::nonce_action( $operation, $key ) ),
			);
		}

		return $credentials;
	}

	/** Send a typed response when the browser no longer has a WordPress session. */
	public function signed_out(): void {
		wp_send_json_error( array(
			'code'    => 'signed_out',
			'message' => __( 'Sign in again and reload this page.', 'd4plib' ),
		), 401 );
	}

	/**
	 * Validate one browser request and return an authoritative view or a typed error.
	 *
	 * @param string $operation Operation selected by the registered hook.
	 */
	private function receive( string $operation ): void {
		if ( ! Request::is_post() ) {
			header( 'Allow: POST' );
			wp_send_json_error( array(
				'code'    => 'invalid_method',
				'message' => __( 'This request requires POST.', 'd4plib' ),
			), 405 );
		}

		$key = $this->field( 'job' );

		if ( ! RunRef::valid_key( $key ) ) {
			$this->invalid_request();
		}

		if ( ! wp_verify_nonce( $this->field( 'nonce' ), self::nonce_action( $operation, $key ) ) ) {
			wp_send_json_error( array(
				'code'    => 'invalid_nonce',
				'message' => __( 'The request expired. Reload this page to continue.', 'd4plib' ),
			), 403 );
		}

		try {
			$jobs     = Jobs::i();
			$spec     = $jobs->definition( $key )->panel();
			$run_id   = $this->field( 'run' );
			$pinned   = $this->field( 'pinned' ) === '1';
			$run      = $run_id === '' ? null : new RunRef( get_current_blog_id(), $key, $run_id );
			$cursor   = $this->field( 'after' );
			$after    = $cursor === '' ? 0 : filter_var( $cursor, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );

			if ( $after === false || ( $run === null && ( $pinned || in_array( $operation, array( 'cancel', 'clear' ), true ) ) ) ) {
				$this->invalid_request();
			}

			if ( ! current_user_can( $spec->view_capability ) ) {
				throw new JobError( 'forbidden', '' );
			}

			switch ( $operation ) {
				case 'start':
					if ( $pinned ) {
						$this->invalid_request();
					}

					$report = $jobs->report( $jobs->start( $key )->run );
					break;
				case 'cancel':
					$jobs->cancel( $run );
					$report = $pinned ? $jobs->report( $run, $after ) : $jobs->current_report( $key, $run_id, $after );
					break;
				case 'clear':
					$jobs->clear( $run );
					$report = $pinned ? null : $jobs->current_report( $key );
					break;
				default:
					$report = $pinned ? $jobs->report( $run, $after ) : $jobs->current_report( $key, $run_id, $after );
					break;
			}

			wp_send_json_success( PanelView::report( $spec, $report, $pinned ) );
		} catch ( InvalidArgumentException ) {
			$this->invalid_request();
		} catch ( JobError $error ) {
			$this->send_job_error( $error );
		}
	}

	/**
	 * Build the nonce action from the operation, current site, and exact registered key.
	 *
	 * @param string $operation Panel operation name.
	 * @param string $key Registered job key.
	 * @return string WordPress nonce action.
	 */
	private static function nonce_action( string $operation, string $key ): string {
		return self::PREFIX . $operation . ':' . get_current_blog_id() . ':' . $key;
	}

	/**
	 * Read a posted string without changing its value.
	 *
	 * @param string $name Field name.
	 * @return string Posted value, or an empty string when absent. Malformed requests end here.
	 */
	private function field( string $name ): string {
		$value = $_POST[ $name ] ?? '';

		if ( ! is_string( $value ) ) {
			$this->invalid_request();
		}

		return wp_unslash( $value );
	}

	/** End a malformed request with a consistent error envelope. */
	private function invalid_request(): void {
		wp_send_json_error( array(
			'code'    => 'invalid_request',
			'message' => __( 'The job request is invalid.', 'd4plib' ),
		), 400 );
	}

	/**
	 * Translate job API errors to public-safe responses.
	 *
	 * @param JobError $error API error containing a stable reason.
	 */
	private function send_job_error( JobError $error ): void {
		[ $status, $message ] = match ( $error->reason ) {
			'forbidden'                => array( 403, __( 'You do not have permission to access this job.', 'd4plib' ) ),
			'missing_run'              => array( 404, __( 'This run is no longer available.', 'd4plib' ) ),
			'unknown_job'              => array( 404, __( 'This job is no longer available.', 'd4plib' ) ),
			'active_run'               => array( 409, __( 'Only a finished run can be cleared.', 'd4plib' ) ),
			'commit_unknown'           => array( 503, __( 'The database could not confirm the update. Refresh before trying again.', 'd4plib' ) ),
			default                    => array( 503, __( 'The job report is temporarily unavailable.', 'd4plib' ) ),
		};

		wp_send_json_error( array( 'code' => $error->reason, 'message' => $message ), $status );
	}
}
