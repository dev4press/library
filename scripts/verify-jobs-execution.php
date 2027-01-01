<?php
/**
 * Verify worker and delivery boundaries on a disposable WordPress installation.
 * Pass the WP-CLI PHAR path and optionally an Ajax fixture key registered by a temporary mu-plugin.
 */

use Dev4Press\v57\Core\Jobs\Dispatch\AjaxTrigger;
use Dev4Press\v57\Core\Jobs\Dispatch\CronTrigger;
use Dev4Press\v57\Core\Jobs\Dispatch\Delivery;
use Dev4Press\v57\Core\Jobs\Execution\Budget;
use Dev4Press\v57\Core\Jobs\Execution\Recovery;
use Dev4Press\v57\Core\Jobs\Jobs;
use Dev4Press\v57\Core\Jobs\ResultQuery;
use Dev4Press\v57\Core\Jobs\RunRef;
use Dev4Press\v57\Core\Jobs\RunStatus;
use Dev4Press\v57\Core\Jobs\Storage\OptionStore;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once __DIR__ . '/jobs-execution-fixture.php';

$store = OptionStore::i();
$jobs = Jobs::i();
$site = get_current_blog_id();
$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
wp_set_current_user( $admin );
$delivery = static function ( RunRef $run ) use ( $store ): Delivery {
	$state = $store->delivery_state( $run );

	return new Delivery( $run, $state['generation'], $state['due_at'] );
};

if ( ( $args[0] ?? '' ) === 'child' ) {
	[ , $boundary, $key, $id ] = $args;
	$jobs->register( new Dev4Press_Jobs_Execution_Fixture( $key ) );
	if ( $boundary === 'claim' ) {
		define( 'D4P_JOBS_TEST_CRASH_CLAIM', true );
	} else {
		add_filter( 'pre_schedule_event', static function ( $result, $event ) {
			if ( $event->hook === CronTrigger::HOOK ) {
				exit( 17 );
			}

			return $result;
		}, 10, 2 );
	}
	if ( $boundary === 'start' ) {
		$jobs->start( $key );
	} else {
		CronTrigger::i()->receive( ...$delivery( new RunRef( $site, $key, $id ) )->args() );
		if ( $boundary === 'terminal' && $store->status( new RunRef( $site, $key, $id ) )->terminal() ) {
			exit( 17 );
		}
	}
	throw new RuntimeException( 'The child did not stop at the requested boundary.' );
}

$check = static function ( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
};
$prefix = 'jobs-execution-test/' . bin2hex( random_bytes( 6 ) );
$keys = array();
$previous_recovery = wp_next_scheduled( Recovery::HOOK );
$cursor_option = 'd4p_jobs_v57_1_recovery_cursor';
$previous_cursor = get_option( $cursor_option, null );
$register = static function ( string $name, string $transport = 'cron' ) use ( $jobs, $prefix, &$keys ): string {
	$key = $prefix . '-' . $name;
	$jobs->register( new Dev4Press_Jobs_Execution_Fixture( $key, $transport ) );
	$keys[] = $key;

	return $key;
};
$child = static function ( string $boundary, string $key, string $id = '-' ) use ( $args ): void {
	$process = proc_open( array( PHP_BINARY, $args[0], '--path=' . ABSPATH, '--url=' . get_site_url(), 'eval-file',
		__FILE__, 'child', $boundary, $key, $id ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	if ( proc_close( $process ) !== 17 ) {
		throw new RuntimeException( 'Child boundary ' . $boundary . ' failed. ' . $output );
	}
	// Another process can have changed the cron array or slot without updating this request's cache.
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'cron', 'options' );
};
$backdate = static function ( RunRef $run, string $field ): void {
	global $wpdb;
	$name = 'd4p_jobs_v57_1_run_' . hash( 'sha256', $run->key ) . '_' . $run->id;
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = JSON_SET(option_value, %s, UNIX_TIMESTAMP() - 1) WHERE option_name = %s",
		'$.' . $field, $name ) );
};
$cron = static function ( RunRef $run, bool $scheduled = true ) use ( $delivery ): void {
	$args = $delivery( $run )->args();
	$date = wp_next_scheduled( CronTrigger::HOOK, $args );
	if ( $scheduled && ! $date ) {
		throw new RuntimeException( 'Expected a scheduled Cron delivery.' );
	}
	if ( $date ) {
		wp_unschedule_event( $date, CronTrigger::HOOK, $args );
	}
	do_action_ref_array( CronTrigger::HOOK, $args );
};

try {
	$check( Budget::memory_bytes( '-1' ) === null && Budget::memory_bytes( '1024' ) === 1024 &&
		Budget::memory_bytes( '2k' ) === 2048 && Budget::memory_bytes( '128M' ) === 128 * 1024 ** 2 &&
		Budget::memory_bytes( '1G' ) === 1024 ** 3, 'memory budget parses bare bytes, suffixes, and unlimited' );
	$key = $register( 'crash' );
	$child( 'start', $key );
	$run = $store->current( $site, $key )->run;
	$check( $store->status( $run )->state === 'queued' && ! wp_next_scheduled( CronTrigger::HOOK, $delivery( $run )->args() ),
		'queued intent survives process exit before first dispatch' );
	Recovery::i()->tick();
	$check( (bool) wp_next_scheduled( CronTrigger::HOOK, $delivery( $run )->args() ), 'periodic recovery schedules committed intent' );

	$child( 'claim', $key, $run->id );
	$check( $store->status( $run )->state === 'running', 'process exit after claim retains the lease' );
	$backdate( $run, 'expires_at' );
	Recovery::i()->tick();
	$check( $store->status( $run )->state === 'retry_wait', 'recovery fences an expired owner and requeues replay-safe work' );
	$backdate( $run, 'due_at' );
	$child( 'continuation', $key, $run->id );
	$check( $store->status( $run )->phase === 'process' && $store->status( $run )->state === 'queued',
		'committed checkpoint survives process exit before continuation dispatch' );

	$called = 0;
	$saw_terminal = false;
	$listener = static function ( RunStatus $status ) use ( $run, $store, &$called, &$saw_terminal ): void {
		if ( $status->run->id === $run->id ) {
			++ $called;
			$saw_terminal = $store->status( $run )->state === 'completed';
			if ( $called === 1 ) {
				throw new RuntimeException( 'Fixture listener exception.' );
			}
		}
	};
	add_action( Recovery::FINISHED, $listener );
	Recovery::i()->tick();
	$child( 'terminal', $key, $run->id );
	$check( $called === 0 && $store->status( $run )->processed === 1, 'terminal commit and notification survive process exit' );
	Recovery::i()->tick();
	$check( $called === 1 && $saw_terminal &&
		$store->status( $run )->notification_error === 'notification_failed', 'listener failure is separate from the terminal outcome' );
	sleep( 5 );
	Recovery::i()->tick();
	$check( $called === 2 && $store->status( $run )->notification_error === null, 'outbox retries with the same run ID' );
	remove_action( Recovery::FINISHED, $listener );

	$retry = $jobs->start( $register( 'retry' ), array( 'scenario' => 'retry' ) )->run;
	$cron( $retry );
	$cron( $retry );
	$check( $store->status( $retry )->state === 'retry_wait' && $store->status( $retry )->attempts === 1, 'temporary error schedules bounded retry' );
	$backdate( $retry, 'due_at' );
	$cron( $retry, false );
	$check( $store->status( $retry )->state === 'failed' && $store->status( $retry )->attempts === 2, 'retry limit terminates the run' );

	$exception = $jobs->start( $register( 'exception' ), array( 'scenario' => 'exception' ) )->run;
	$cron( $exception );
	$cron( $exception );
	$check( $store->status( $exception )->error['code'] === 'process_failed', 'unexpected definition exception records a safe failure' );

	$cancel = $jobs->start( $register( 'cancel' ) )->run;
	$owner = $store->claim( $cancel, 1 );
	$jobs->cancel( $cancel );
	$check( ! $store->can_work( $owner ), 'cooperative work check observes cancellation' );
	$backdate( $cancel, 'expires_at' );
	Recovery::i()->tick();
	$check( $store->status( $cancel )->state === 'cancelled', 'recovery finalizes a crashed cancelling slice' );

	$fail = static fn( $pre, $event ) => $event->hook === CronTrigger::HOOK ? new WP_Error( 'fixture_rejected' ) : $pre;
	add_filter( 'pre_schedule_event', $fail, 10, 2 );
	$undelivered = $jobs->start( $register( 'dispatch' ) )->run;
	remove_filter( 'pre_schedule_event', $fail, 10 );
	$check( $store->status( $undelivered )->dispatch_error === 'cron_schedule_failed', 'scheduling failure is visible on queued run' );
	Recovery::i()->tick();
	$cron( $undelivered );
	$check( $store->status( $undelivered )->dispatch_error === null, 'recovery dispatches again and a claim clears the diagnostic' );

	$key = $args[1] ?? '';
	if ( $key !== '' ) {
		$jobs->definition( $key );
		$keys[] = $key;
	} else {
		$key = $register( 'ajax', 'ajax' );
	}

	$wire = null;
	$loopback = static function ( $pre, $request ) use ( &$wire ) {
		if ( ( $request['body']['action'] ?? null ) === AjaxTrigger::ACTION ) {
			$wire = $request['body'];

			return array( 'response' => array( 'code' => 200 ) );
		}

		return $pre;
	};
	add_filter( 'pre_http_request', $loopback, 10, 2 );
	$ajax_run = $jobs->start( $key )->run;
	remove_filter( 'pre_http_request', $loopback, 10 );
	$ajax = AjaxTrigger::i()->authenticate( $wire['payload'], $wire['signature'], $site, time() );
	foreach ( array( array( $site + 1, time() ), array( $site, time() + 61 ) ) as [ $wrong_site, $time ] ) {
		try {
			AjaxTrigger::i()->authenticate( $wire['payload'], $wire['signature'], $wrong_site, $time );
			throw new RuntimeException( 'Unexpected accepted credential.' );
		} catch ( InvalidArgumentException ) {
			continue;
		}
	}
	$check( $ajax->generation === 1, 'signed Ajax transport rejects expired and cross-site credentials' );
	Recovery::i()->tick();
	$check( (bool) wp_next_scheduled( CronTrigger::HOOK, $ajax->args() ), 'lost Ajax request is recovered over Cron' );

	if ( isset( $args[1] ) ) {
		$url = admin_url( 'admin-ajax.php' );
		$options = array( 'timeout' => 10, 'redirection' => 0, 'body' => $wire );
		// A local fixture may explicitly use a self-signed HTTPS certificate.
		if ( in_array( 'fixture-self-signed', $args, true ) ) {
			$options['sslverify'] = false;
		}
		$invalid = $options;
		$invalid['body']['signature'] = str_repeat( '0', 64 );
		$response = wp_remote_post( $url, $invalid );
		$http_status = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_response_code( $response );
		$check( $http_status === 403, 'real Ajax endpoint rejects invalid credentials (HTTP result ' . $http_status . ')' );
		$response = wp_remote_post( $url, $options );
		$http_status = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_response_code( $response );
		$check( $http_status === 204, 'real Ajax endpoint executes an authenticated delivery (HTTP result ' . $http_status . ')' );
	} else {
		Dev4Press\v57\Core\Jobs\Execution\Worker::i()->handle( $ajax );
	}
	// Replay the exact same generation through Cron after Ajax claimed it.
	do_action_ref_array( CronTrigger::HOOK, $ajax->args() );
	$status = $store->status( $ajax_run );
	if ( $status->state === 'queued' ) {
		$cron( $ajax_run, false );
	}
	$status = $store->status( $ajax_run );
	for ( $wait = 0; $status->state === 'running' && $wait < 20; ++ $wait ) {
		usleep( 250000 );
		$status = $store->status( $ajax_run );
	}
	$check( $status->slices === 2 && $status->processed === 1 &&
		$store->read_results( $ajax_run, new ResultQuery( 'findings' ) )->count === 1, 'Cron and Ajax cannot both advance the same generation' );
} finally {
	global $wpdb;
	foreach ( _get_cron_array() as $timestamp => $hooks ) {
		foreach ( $hooks[ CronTrigger::HOOK ] ?? array() as $event ) {
			if ( in_array( $event['args'][2] ?? '', $keys, true ) ) {
				wp_unschedule_event( $timestamp, CronTrigger::HOOK, $event['args'] );
			}
		}
	}
	foreach ( $keys as $key ) {
		$hash = hash( 'sha256', $key );
		foreach ( array( 'run', 'retired', 'slot', 'notify' ) as $record ) {
			$name = 'd4p_jobs_v57_1_' . $record . '_' . $hash;
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s",
				$name, $wpdb->esc_like( $name . '_' ) . '%' ) );
			foreach ( $names as $option_name ) {
				delete_option( $option_name );
			}
		}
	}
	if ( $previous_cursor === null ) {
		delete_option( $cursor_option );
	} else {
		update_option( $cursor_option, $previous_cursor, false );
	}
	if ( ! $previous_recovery ) {
		wp_clear_scheduled_hook( Recovery::HOOK );
	}
}
