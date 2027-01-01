<?php

namespace Dev4Press\v57\Core\Task;

use Dev4Press\v57\Core\Base\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class CRON extends Background {
	protected string $method = 'cron';
	protected string $job = '';

	protected function __construct() {
		parent::__construct();

		add_action( $this->job, array( $this, 'handler' ) );
	}

	protected function spawn(): void {
		if ( ! wp_next_scheduled( $this->job ) ) {
			wp_schedule_single_event( time() + $this->delay, $this->job );
		}
	}
}
