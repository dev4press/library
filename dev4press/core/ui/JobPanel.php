<?php

namespace Dev4Press\v57\Core\UI;

use Dev4Press\v57\Core\Jobs\Admin;
use Dev4Press\v57\Core\Jobs\JobError;
use Dev4Press\v57\Core\Jobs\Jobs;
use Dev4Press\v57\Core\Jobs\PanelView;
use Dev4Press\v57\Core\Jobs\RunRef;

/**
 * Renders the shared job panel on a consuming plugin's admin screen.
 *
 * Instances share the plugin's asset loader. Each render has a distinct root and holds
 * its selection in the markup so several panels can be used on the same screen.
 */
final class JobPanel {
	/**
	 * Store the asset loader for this plugin's admin screens.
	 *
	 * @param Enqueue $assets The consuming plugin's library asset loader.
	 */
	private function __construct( private Enqueue $assets ) {
	}

	/**
	 * Get the panel service for a library admin object.
	 *
	 * @param \Dev4Press\v57\Core\Admin\Plugin|\Dev4Press\v57\Core\Admin\Menu\Plugin|\Dev4Press\v57\Core\Admin\Submenu\Plugin $admin Consuming admin controller.
	 * @return self The shared renderer for that plugin.
	 */
	public static function i( $admin ): self {
		static $instances = array();

		return $instances[ $admin->plugin ] ??= new self( Enqueue::i( $admin ) );
	}

	/** Enqueue the versioned panel assets on the plugin's owning admin screen. */
	public function enqueue(): void {
		$this->assets->js( 'job-panel' )->css( 'job-panel' );
	}

	/**
	 * Render the current run, an empty panel, or a specific retained run.
	 *
	 * @param string $key Registered job key.
	 * @param RunRef|null $run Historical selection on the current site, if any.
	 */
	public function render( string $key, ?RunRef $run = null ): void {
		if ( $run !== null && ( $run->key !== $key || $run->site !== get_current_blog_id() ) ) {
			return;
		}

		$jobs = Jobs::i();

		try {
			$spec = $jobs->definition( $key )->panel();

			if ( ! current_user_can( $spec->view_capability ) ) {
				return;
			}

			$report = $run ? $jobs->report( $run ) : $jobs->current_report( $key );
		} catch ( JobError $error ) {
			if ( in_array( $error->reason, array( 'forbidden', 'unknown_job', 'invalid_key' ), true ) ) {
				return;
			}

			if ( $run === null || $error->reason !== 'missing_run' ) {
				echo '<p role="status">' . esc_html__( 'The job report is temporarily unavailable.', 'd4plib' ) . '</p>';

				return;
			}

			$report = null;
		}

		$id   = wp_unique_id( 'd4p-job-panel-' );
		$view = PanelView::report( $spec, $report, $run !== null );
		$data = array(
			'key'       => $key,
			'pinned'    => $run?->id,
			'endpoint'  => admin_url( 'admin-ajax.php' ),
			'requests'  => Admin::credentials( $key ),
			'report'    => $view,
			'strings'   => array(
				'disconnected' => __( 'Live updates are unavailable. The last successful report is shown below.', 'd4plib' ),
				'unavailable'  => __( 'The job report is temporarily unavailable.', 'd4plib' ),
			),
		);

		include DEV4PRESS_V57_PATH . 'forms/jobs/panel.php';
	}
}
