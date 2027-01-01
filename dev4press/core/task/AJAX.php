<?php

namespace Dev4Press\v57\Core\Task;

use Dev4Press\v57\Core\Base\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class AJAX extends Background {
	protected string $method = 'ajax';
	protected string $nonce = '';
	protected string $action = '';

	protected function __construct() {
		parent::__construct();

		add_action( 'wp_ajax_' . $this->action, array( $this, 'handler' ) );
		add_action( 'wp_ajax_nopriv_' . $this->action, array( $this, 'handler' ) );
	}

	protected function prepare(): void {
		if ( isset( $_REQUEST['_ajax_nonce'] ) && wp_verify_nonce( $_REQUEST['_ajax_nonce'], $this->nonce ) ) {
			return;
		}

		wp_die( - 1 );
	}

	protected function spawn(): void {
		$url = admin_url( 'admin-ajax.php' );
		$url = add_query_arg( array(
			'action'      => $this->action,
			'_ajax_nonce' => wp_create_nonce( $this->nonce ),
		), $url );

		sleep( $this->delay );

		wp_remote_get( $url,
			array(
				'method'      => 'GET',
				'timeout'     => 60,
				'redirection' => 5,
				'httpversion' => '1.1',
				'blocking'    => false,
				'headers'     => array(),
			)
		);

		if ( wp_doing_ajax() ) {
			header( "Expires: Wed, 10 Aug 2000 00:00:00 GMT" );
			header( "Last-Modified: " . gmdate( "D, d M Y H:i:s" ) . " GMT" );
			header( "Cache-Control: no-store, no-cache, must-revalidate" );
			header( "Cache-Control: post-check=0, pre-check=0", false );
			header( "Pragma: no-cache" );

			http_response_code( 204 );
			die();
		}
	}
}
