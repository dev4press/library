<?php

namespace Dev4Press\v57\Core\Options;

use Dev4Press\v57\Core\Admin\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Settings {
	protected array $settings;

	protected function __construct() {
		$this->init();
	}

	public static function instance(): static {
		static $instance = array();

		if ( ! isset( $instance[ static::class ] ) ) {
			$instance[ static::class ] = new static();
		}

		return $instance[ static::class ];
	}

	public function i( string $type, string $name, string $title, string $notice, string $input ): Element {
		return Element::i( $type, $name, $title, $notice, $input, $this->value( $name, $type ) );
	}

	public function info( string $title, string $notice ): Element {
		return Element::info( $title, $notice );
	}

	public function upsell( string $content ): array {
		return array(
			'pro_features' => array(
				'name'     => __( 'Get more options with Pro version', 'd4plib' ),
				'sections' => array(
					array(
						'settings' => array(
							$this->info( __( 'Additional Options', 'd4plib' ), $content ),
						),
					),
				),
				'args'     => array(
					'class' => 'd4p-group-card-upsell',
				),
				'footer'   => array(
					'content' => '<a class="button-primary" href="' . $this->admin()->plugin()->fs()->get_upgrade_url() . '">' . __( 'Upgrade to the Pro version', 'd4plib' ) . '</a>',
				),
			),
		);
	}

	public function all() {
		return $this->settings;
	}

	public function get( $panel, $group = '' ) {
		if ( $group == '' ) {
			return $this->settings[ $panel ];
		} else {
			return $this->settings[ $panel ][ $group ];
		}
	}

	public function settings( $panel ): array {
		$list = array();

		if ( in_array( $panel, array( 'index', 'full' ) ) ) {
			foreach ( $this->settings as $panel ) {
				foreach ( $panel as $obj ) {
					$list = array_merge( $list, $this->settings_from_panel( $obj ) );
				}
			}
		} else {
			foreach ( $this->settings[ $panel ] as $obj ) {
				$list = array_merge( $list, $this->settings_from_panel( $obj ) );
			}
		}

		return $list;
	}

	public function settings_from_panel( $obj ): array {
		$list = array();

		if ( isset( $obj['settings'] ) ) {
			$obj['sections'] = array(
				'label'    => '',
				'name'     => '',
				'class'    => '',
				'settings' => $obj['settings'],
			);
			unset( $obj['settings'] );
		}

		foreach ( $obj['sections'] as $s ) {
			foreach ( $s['settings'] as $o ) {
				if ( ! empty( $o->type ) ) {
					$list[] = $o;
				}
			}
		}

		return $list;
	}

	abstract protected function init();

	/** @return Plugin */
	abstract protected function admin();

	abstract protected function value( $name, $group = 'settings', $default = null );
}
