<?php

namespace Dev4Press\v57\Core\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Element {
	public string $type;
	public string $name;
	public string $title;
	public string $notice;
	public string $input;
	public string $source;

	public array $args = array();
	public array $switch = array();
	public array $more = array();
	public array $buttons = array();
	public string $more_method = 'list';
	public string $more_label = '';

	public mixed $value;
	public mixed $data;

	public function __construct( string $type, string $name, string $title = '', string $notice = '', string $input = 'text', $value = '' ) {
		$this->type   = $type;
		$this->name   = $name;
		$this->title  = $title;
		$this->notice = $notice;
		$this->input  = $input;
		$this->value  = $value;
	}

	public static function i( string $type, string $name, string $title = '', string $notice = '', string $input = 'text', $value = '' ): Element {
		return new Element( $type, $name, $title, $notice, $input, $value );
	}

	public static function f( string $name, string $title = '', string $notice = '', string $input = '', $value = '' ): Element {
		return new Element( 'features', $name, $title, $notice, $input, $value );
	}

	public static function s( string $name, string $title = '', string $notice = '', string $input = '', $value = '' ): Element {
		return new Element( 'settings', $name, $title, $notice, $input, $value );
	}

	public static function l( string $type, string $name, string $title = '', string $notice = '', string $input = 'text', $value = '', string $source = '', $data = '', $args = array() ): Element {
		return self::i( $type, $name, $title, $notice, $input, $value )->data( $source, $data )->args( $args );
	}

	public static function info( string $title = '', string $notice = '', array $more = array(), string $method = 'list' ): Element {
		return self::i( '', '', $title, $notice, Type::INFO )->more( $more, $method );
	}

	public function data( string $source = '', $data = '' ): Element {
		$this->source = $source;
		$this->data   = $data;

		return $this;
	}

	public function args( array $args = array() ): Element {
		$this->args = $args;

		return $this;
	}

	public function more( array $more = array(), string $method = 'list', string $label = '' ): Element {
		$this->more        = $more;
		$this->more_method = $method;
		$this->more_label  = $label;

		return $this;
	}

	public function buttons( array $buttons = array() ): Element {
		$this->buttons = $buttons;

		return $this;
	}

	public function switch( array $args = array() ): Element {
		$default = array(
			'type'  => 'option',
			'role'  => '',
			'value' => '',
			'ref'   => '',
		);

		$this->switch = wp_parse_args( $args, $default );

		return $this;
	}
}
