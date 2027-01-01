<?php

namespace Dev4Press\v57\Generator\Text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Words extends Generator {
	protected bool $first = false;
	protected int $first_count = 0;

	protected array $words = array();

	public function words( $count = 1, $tags = false, $array = false ) {
		$words      = array();
		$count      = absint( $count );
		$word_count = 0;

		while ( $word_count < $count ) {
			$shuffle = true;

			while ( $shuffle ) {
				$this->shuffle();

				if ( ! $word_count || $words[ $word_count - 1 ] != $this->words[0] ) {
					$words      = array_merge( $words, $this->words );
					$word_count = count( $words );
					$shuffle    = false;
				}
			}
		}

		$words = array_slice( $words, 0, $count );

		return $this->output( $words, $tags, $array );
	}

	public function protected_first( $count = 0 ) : Words {
		if ( $count == 0 ) {
			$this->first       = false;
			$this->first_count = 0;
		} else {
			$this->first       = true;
			$this->first_count = $count;
		}

		return $this;
	}

	private function shuffle() {
		if ( $this->first && $this->first_count > 0 ) {
			$this->first = array_slice( $this->words, 0, $this->first_count );
			$this->words = array_slice( $this->words, $this->first_count );

			shuffle( $this->words );

			$this->words = $this->first + $this->words;

			$this->first = false;
		} else {
			shuffle( $this->words );
		}
	}
}
