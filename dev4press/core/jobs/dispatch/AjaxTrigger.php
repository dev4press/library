<?php

namespace Dev4Press\v57\Core\Jobs\Dispatch;

use Dev4Press\v57\Core\Jobs\Execution\Worker;
use Dev4Press\v57\Core\Quick\Request;
use InvalidArgumentException;

/**
 * Delivers an immediate continuation by authenticated server-to-server POST.
 *
 * Its short-lived credential authorizes an attempt to claim one generation.
 *
 * @internal
 */
final class AjaxTrigger {
	/** WordPress Ajax action used by the worker loopback. */
	public const ACTION = 'dev4press_v57_jobs_deliver';

	/** Lifetime of a new credential in seconds. */
	private const TTL = 60;

	/** Register the same endpoint for both WordPress Ajax login states. */
	private function __construct() {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'receive' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'receive' ) );
	}

	/** @return self The request-local Ajax transport. */
	public static function i(): self {
		static $instance;

		return $instance ??= new self();
	}

	/**
	 * Submit the delivery to this site's configured worker endpoint.
	 *
	 * @param Delivery $delivery A due continuation.
	 *
	 * @return DispatchResult Whether the HTTP client opened the request successfully.
	 */
	public function dispatch( Delivery $delivery ): DispatchResult {
		$payload = wp_json_encode( array( $delivery->args(), time() + self::TTL ) );
		$result  = wp_remote_post( admin_url( 'admin-ajax.php' ), array(
			'blocking'    => false,
			'timeout'     => 1,
			'redirection' => 0,
			'body'        => array(
				'action'    => self::ACTION,
				'payload'   => $payload,
				'signature' => $this->signature( $payload ),
			),
		) );

		return new DispatchResult( is_wp_error( $result ) ? 'ajax_request_failed' : null );
	}

	/** Accept a signed POST and return an empty response after handling the delivery. */
	public function receive(): void {
		if ( ! Request::is_post() ) {
			wp_die( '', '', array( 'response' => 405 ) );
		}

		$payload   = isset( $_POST['payload'] ) && is_string( $_POST['payload'] ) ? wp_unslash( $_POST['payload'] ) : '';
		$signature = isset( $_POST['signature'] ) && is_string( $_POST['signature'] ) ? wp_unslash( $_POST['signature'] ) : '';

		try {
			$delivery = $this->authenticate( $payload, $signature, get_current_blog_id(), time() );
		} catch ( InvalidArgumentException ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		Worker::i()->handle( $delivery );
		wp_die( '', '', array( 'response' => 204 ) );
	}

	/**
	 * Check a credential against its payload, site, and validity window.
	 *
	 * @param string $payload Signed JSON containing the delivery arguments and expiry.
	 * @param string $signature Hexadecimal HMAC from the sending server.
	 * @param int $site Site serving the request.
	 * @param int $now Current Unix timestamp.
	 *
	 * @return Delivery The authenticated continuation.
	 * @throws InvalidArgumentException If authentication or payload validation fails.
	 */
	public function authenticate( string $payload, string $signature, int $site, int $now ): Delivery {
		if ( strlen( $payload ) > 512 || strlen( $signature ) !== 64 || ! hash_equals( $this->signature( $payload ), $signature ) ) {
			throw new InvalidArgumentException( 'Invalid job delivery credential.' );
		}

		$decoded = json_decode( $payload, true, 8 );
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) || count( $decoded ) !== 2 ||
		     ! is_array( $decoded[0] ) || ! is_int( $decoded[1] ) || $decoded[1] <= $now || $decoded[1] > $now + self::TTL
		) {
			throw new InvalidArgumentException( 'Invalid or expired job delivery credential.' );
		}

		$delivery = Delivery::from_args( $decoded[0] );
		if ( $delivery->run->site !== $site ) {
			throw new InvalidArgumentException( 'Invalid job delivery site.' );
		}

		return $delivery;
	}

	/**
	 * Sign a worker payload using the configured WordPress authentication salt.
	 *
	 * @param string $payload Canonical encoded delivery credential.
	 *
	 * @return string Hexadecimal HMAC.
	 */
	private function signature( string $payload ): string {
		return hash_hmac( 'sha256', self::ACTION . ':' . $payload, wp_salt( 'auth' ) );
	}
}
