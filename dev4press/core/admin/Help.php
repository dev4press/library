<?php

namespace Dev4Press\v57\Core\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Help {
	protected $admin;

	protected function __construct( $admin ) {
		$this->admin = $admin;
	}

	/** @deprecated 5.5.0 Use self::i() instead. To be removed in 5.7.0. */
	public static function instance( $admin ): static {
		return static::i( $admin );
	}

	public static function i( $admin ): static {
		static $instance = array();

		if ( ! isset( $instance[ static::class ] ) ) {
			$instance[ static::class ] = new static( $admin );
		}

		return $instance[ static::class ];
	}

	/** @return Plugin|\Dev4Press\v57\Core\Admin\Menu\Plugin|\Dev4Press\v57\Core\Admin\Submenu\Plugin */
	protected function a() {
		return $this->admin;
	}

	protected function panel(): string {
		return $this->a()->panel;
	}

	protected function subpanel(): string {
		return $this->a()->subpanel;
	}

	protected function tab( $code, $title, $content ) {
		$this->a()->screen()->add_help_tab(
			array(
				'id'      => $this->a()->plugin . '-' . $this->a()->panel . '-' . $code,
				'title'   => $title,
				'content' => '<h2>' . $title . '</h2>' . $content,
			)
		);
	}
}
