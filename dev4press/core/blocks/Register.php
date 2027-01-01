<?php

namespace Dev4Press\v57\Core\Blocks;

use Dev4Press\v57\WordPress;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Register {
	public function __construct() {
		add_action( 'init', array( $this, 'blocks' ), 20 );

		if ( WordPress::i()->is_version_equal_or_higher( '5.8', 'wp' ) ) {
			add_filter( 'block_categories_all', array( $this, 'categories' ) );
		} else {
			add_filter( 'block_categories', array( $this, 'categories' ) );
		}

		add_filter( 'widget_types_to_hide_from_legacy_widget_block', array( $this, 'hide_equivalent_widgets' ) );
	}

	public function is_editor(): bool {
		return WordPress::i()->is_rest() && isset( $_GET['context'] ) && $_GET['context'] === 'edit'; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function categories( array $categories ): array {
		return $categories;
	}

	public function hide_equivalent_widgets( $widgets ): array {
		return $widgets;
	}

	public function blocks() {

	}

	protected function _register_script() {

	}

	protected function _register_style() {

	}
}
