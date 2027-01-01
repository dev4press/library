<?php

namespace Dev4Press\v57\Core\Helpers;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Error extends WP_Error {
	public function has_errors(): bool {
		return ! empty( $this->errors );
	}

	public function merge_errors( $errors ): void {
		$this->errors = array_merge( $this->errors, $errors );
	}

	public function merge_errors_data( $error_data ): void {
		$this->error_data = array_merge( $this->error_data, $error_data );
	}
}
