<?php

namespace Dev4Press\v57\Core\Task;

abstract class Job {
	protected $data;
	protected int $max;
	protected int $timer = 0;
	protected int $offset = 5;

	protected function __construct() {
		$this->timer = $this->now();
		$this->max   = absint( ini_get( 'max_execution_time' ) );

		if ( $this->max == 0 ) {
			$this->max = 30;
		}

		$this->prepare();
	}

	/** @deprecated 5.5.0 Use self::i() instead. To be removed in 5.7.0. */
	public static function instance(): static {
		return static::i();
	}

	public static function i(): static {
		static $instance = array();

		if ( ! isset( $instance[ static::class ] ) ) {
			$instance[ static::class ] = new static();
		}

		return $instance[ static::class ];
	}

	public function run() {
		while ( $this->is_on_time() && $this->has_more() ) {
			$this->item();
		}
	}

	public function now() {
		return microtime( true );
	}

	public function elapsed() {
		return $this->now() - $this->timer;
	}

	public function is_on_time(): bool {
		return $this->elapsed() < $this->max - $this->offset;
	}

	abstract protected function prepare();

	abstract protected function item();

	abstract protected function finish();

	abstract protected function has_more(): bool;
}
