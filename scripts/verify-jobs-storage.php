<?php
/**
 * Run via wp eval-file with the WP-CLI executable path, and optionally a second test site ID.
 * Use a disposable installation for object-cache flush and multisite testing.
 */

use Dev4Press\v57\Core\Jobs\Definition;
use Dev4Press\v57\Core\Jobs\Execution\Recovery;
use Dev4Press\v57\Core\Jobs\JobError;
use Dev4Press\v57\Core\Jobs\Jobs;
use Dev4Press\v57\Core\Jobs\PanelSpec;
use Dev4Press\v57\Core\Jobs\Policy;
use Dev4Press\v57\Core\Jobs\ResultQuery;
use Dev4Press\v57\Core\Jobs\RunRef;
use Dev4Press\v57\Core\Jobs\StartContext;
use Dev4Press\v57\Core\Jobs\Step;
use Dev4Press\v57\Core\Jobs\Storage\OptionStore;
use Dev4Press\v57\Core\Jobs\WorkContext;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once dirname( __DIR__ ) . '/core.php';

$store = OptionStore::i();
$site = get_current_blog_id();
$args = $args ?? array();

if ( ( $args[0] ?? '' ) === 'contender' ) {
	[ , $operation, $key, $run_id, $start_at ] = $args;
	while ( microtime( true ) < (float) $start_at ) {
		usleep( 10000 );
	}
	if ( $operation === 'start' ) {
		$result = $store->start_or_get( $site, $key, array(), new Policy(), 1 );
		echo wp_json_encode( array( $result->run->id, $result->created ) );
	} else {
		$claim = $store->claim( new RunRef( $site, $key, $run_id ), 1 );
		echo wp_json_encode( $claim ? array( $claim->generation, $claim->revision, $claim->token, $claim->expires_at, $claim->header ) : null );
	}
	return;
}

$expect = static function ( bool $condition, string $label ) : void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
};
$throws = static function ( string $code, callable $call ) : bool {
	try {
		$call();
	} catch ( JobError $error ) {
		return $error->reason === $code;
	}
	return false;
};
$prefix = 'jobs-test/' . bin2hex( random_bytes( 6 ) );
$key = $prefix . '-main';
$other = $prefix . '-other';
$fixtures = array( $site => array( $key, $other ) );
$second = (int) ( $args[1] ?? 0 );
$previous_recovery = wp_next_scheduled( Recovery::HOOK );
$cli = $args[0] ?? '';
$url = get_site_url();
$race = static function ( string $operation, string $key, string $id = '-' ) use ( $cli, $url ) : array {
	$children = array();
	$start_at = microtime( true ) + 1.5;
	for ( $i = 0; $i < 2; ++$i ) {
		$command = array( PHP_BINARY, $cli, '--path=' . ABSPATH, '--url=' . $url, 'eval-file', __FILE__,
			'contender', $operation, $key, $id, (string) $start_at );
		$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$children[] = array( $process, $pipes );
	}
	$results = array();
	foreach ( $children as [ $process, $pipes ] ) {
		$output = stream_get_contents( $pipes[1] );
		$errors = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		if ( proc_close( $process ) !== 0 ) {
			throw new RuntimeException( $errors . $output );
		}
		$results[] = json_decode( $output, true, 64, JSON_THROW_ON_ERROR );
	}
	return $results;
};

try {
	$starts = $race( 'start', $key );
	$expect( $starts[0][0] === $starts[1][0] && $starts[0][1] !== $starts[1][1], 'concurrent duplicate start' );
	$run = new RunRef( $site, $key, $starts[0][0] );
	$claims = $race( 'claim', $key, $run->id );
	$expect( ( $claims[0] === null ) !== ( $claims[1] === null ), 'competing claims accept one owner' );
	$claim = new Dev4Press\v57\Core\Jobs\Storage\Claim( $run, ...( $claims[0] ?? $claims[1] ) );

	$other_run = $store->start_or_get( $site, $other, array(), new Policy(), 1 )->run;
	$other_claim = $store->claim( $other_run, 1 );
	$expect( $store->commit_step( $other_claim, Step::complete( array(), 1 ) )->state === 'completed' &&
		$store->status( $run )->state === 'running', 'independent job keys' );
	$expect( $store->request_cancel( $other_run )->state === 'completed', 'completion before cancellation' );

	$query = new ResultQuery( 'findings' );
	// Force publication of a full first page before the second collection rejects its record.
	$invalid = Step::advance( array( 'id' => 52 ), 52, array( 'results' => array(
		'findings' => array_fill( 0, 51, array( 'id' => 1 ) ),
		'oversized' => array( array( 'value' => str_repeat( 'x', 65536 ) ) ),
	) ) );
	$expect( $throws( 'invalid_payload', fn () => $store->commit_step( $claim, $invalid ) ) &&
		$store->read_results( $run, $query )->count === 0 && $store->status( $run )->processed === 0 &&
		$store->status( $run )->revision === $claim->revision, 'rollback after writing result pages' );
	$option = 'd4p_jobs_v57_1_run_' . hash( 'sha256', $key ) . '_' . $run->id;
	$page_option = $option . '_r_' . substr( hash( 'sha256', 'findings' ), 0, 32 ) . '_0';
	$expect( get_option( $page_option, false ) === false, 'rolled-back page is absent in options' );

	$step = Step::advance( array( 'id' => 1 ), 1, array(
		'total' => 3, 'accuracy' => 'estimated', 'summary' => array( 'found' => 1 ),
		'results' => array( 'findings' => array( array( 'id' => 1 ) ) ),
		'activity' => array( array( 'severity' => 'info', 'code' => 'scanned', 'params' => array( 1 ) ) ),
	) );
	$expect( $store->commit_step( $claim, $step )->phase === 'process', 'initialize commits a checkpoint and advances phase' );
	$expect( $throws( 'stale_claim', fn () => $store->commit_step( $claim, $step ) ), 'previous generation is fenced' );
	$claim = $store->claim( $run, 2 );

	wp_cache_set( $option, '{"state":"queued"}', 'options' );
	$expect( $store->status( $run )->state === 'running', 'stale option cache is ignored' );
	if ( $second ) {
		wp_cache_flush();
	} else {
		wp_cache_delete( $option, 'options' );
	}
	$expect( $store->status( $run )->state === 'running', 'run survives cache eviction' );
	$expect( $store->request_cancel( $run )->state === 'cancelling', 'running cancellation recorded' );
	$expect( $store->commit_step( $claim, Step::complete( array( 'id' => 2 ), 1, array(
		'results' => array( 'findings' => array( array( 'id' => 2 ) ) ),
	) ) )->state === 'cancelled' && $store->read_results( $run, $query )->records === array( array( 'id' => 1 ) ) &&
		$store->read_report( $run )->next === 1, 'cancellation before completion preserves committed results and activity' );

	$run = $store->start_or_get( $site, $key, array(), new Policy(), 1 )->run;
	$claim = $store->claim( $run, 1 );
	$store->request_cancel( $run );
	// Backdate only the synthetic run's lease using database time.
	global $wpdb;
	$option = 'd4p_jobs_v57_1_run_' . hash( 'sha256', $key ) . '_' . $run->id;
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options}
		SET option_value = JSON_SET(option_value, '$.expires_at', UNIX_TIMESTAMP() - 1) WHERE option_name = %s", $option ) );
	$expect( $updated === 1 && $store->recover_expired( $run )->state === 'cancelled' &&
		$throws( 'stale_claim', fn () => $store->commit_step( $claim, Step::complete( array() ) ) ), 'expired cancellation fences its previous owner' );

	$store->clear_terminal( $run );
	$expect( $throws( 'missing_run', fn () => $store->status( $run ) ) &&
		$store->current( $site, $key )->run->id === $starts[0][0], 'clear preserves the other retained run' );

	$retain_one = new Policy( retain_runs: 1 );
	$cancelled = $store->start_or_get( $site, $other, array(), $retain_one, 1 )->run;
	$store->request_cancel( $cancelled );
	$expect( $store->status( $other_run )->state === 'completed', 'retention protects the latest completed run' );
	$replacement = $store->start_or_get( $site, $other, array(), $retain_one, 1 )->run;
	$store->commit_step( $store->claim( $replacement, 1 ), Step::complete( array() ) );
	$store->collect_retired( $site, $other );
	$expect( $store->current( $site, $other )->run->id === $replacement->id &&
		$throws( 'missing_run', fn () => $store->status( $other_run ) ) &&
		$throws( 'missing_run', fn () => $store->status( $cancelled ) ), 'retirement unlinks only older runs' );

	$definition = new class( $key ) extends Definition {
		public function __construct( private string $test_key ) {}
		public function key() : string { return $this->test_key; }
		public function panel() : PanelSpec { return new PanelSpec( 'Test', 'manage_options', 'manage_options' ); }
		public function initialize( StartContext $start ) : Step { return Step::complete( array() ); }
		public function process( WorkContext $work ) : Step { return Step::complete( array() ); }
	};
	Jobs::i()->register( $definition );
	wp_set_current_user( 0 );
	$expect( $throws( 'forbidden', fn () => Jobs::i()->current( $key ) ), 'public API denies unauthorized reads' );
	$expect( $throws( 'forbidden', fn () => Jobs::i()->current_report( $key ) ), 'current report requires viewing capability' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	wp_set_current_user( $admin );
	$expect( Jobs::i()->current( $key )->state === 'cancelled', 'public API exposes authorized status' );

	$old_report = Jobs::i()->current_report( $key );
	$report_run = $store->start_or_get( $site, $key, array(), new Policy(), 1 )->run;
	$store->commit_step( $store->claim( $report_run, 1 ), Step::complete( array(), 1, array(
		'activity' => array( array( 'code' => 'reported', 'severity' => 'info' ) ),
	) ) );
	$new_report = Jobs::i()->current_report( $key, $old_report->status->run->id, $old_report->next );
	$expect( $new_report->status->run->id === $report_run->id && $new_report->status->processed === 1 &&
		count( $new_report->events ) === 1 && $new_report->next === 1, 'switching current runs resets the activity cursor' );
	$expect( Jobs::i()->current_report( $key, $report_run->id, $new_report->next )->events === array(),
		'polling the same run resumes from the activity cursor' );

	if ( $second ) {
		$fixtures[ $second ] = array( $key );
		$primary_run = $store->start_or_get( $site, $key, array(), new Policy(), 1 )->run;
		$secondary_run = $store->start_or_get( $second, $key, array(), new Policy(), 1 )->run;
		$primary = $store->claim( $primary_run, 1 );
		$secondary = $store->claim( $secondary_run, 1 );
		$store->commit_step( $secondary, Step::complete( array(), 7 ) );
		$expect( $store->status( $primary_run )->state === 'running' &&
			$store->status( $secondary_run )->processed === 7 && get_current_blog_id() === $site, 'same job progresses on independent sites and restores site context' );
		$store->commit_step( $primary, Step::complete( array(), 1 ) );
	}

	echo 'Object cache: ' . ( wp_using_ext_object_cache() ? 'persistent drop-in' : 'default WordPress cache' ) . "\n";
} finally {
	global $wpdb;
	if ( ! $previous_recovery ) {
		wp_clear_scheduled_hook( Recovery::HOOK );
	}
	foreach ( $fixtures as $fixture_site => $keys ) {
		if ( $fixture_site !== $site ) {
			switch_to_blog( $fixture_site );
		}
		foreach ( $keys as $fixture_key ) {
			$hash = hash( 'sha256', $fixture_key );
			foreach ( array( 'run', 'retired', 'slot' ) as $record ) {
				$name = 'd4p_jobs_v57_1_' . $record . '_' . $hash;
				$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s",
					$name, $wpdb->esc_like( $name . '_' ) . '%' ) );
				foreach ( $names as $option_name ) {
					delete_option( $option_name );
				}
			}
		}
		if ( $fixture_site !== $site ) {
			restore_current_blog();
		}
	}
}
