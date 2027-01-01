<?php

namespace Dev4Press\v57\Core\Iterator;

use RecursiveFilterIterator;
use RecursiveIterator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DirectoryFilter extends RecursiveFilterIterator {
	public array $exclude_paths;
	public array $exclude_names;

	public function __construct( RecursiveIterator $iterator, array $exclude_paths = array(), array $exclude_names = array() ) {
		parent::__construct( $iterator );

		$this->exclude_paths = $exclude_paths;
		$this->exclude_names = $exclude_names;
	}

	public function accept(): bool {
		$pt = wp_normalize_path( $this->current()->getPathname() );
		$nm = $this->current()->getFilename();

		if ( in_array( $nm, $this->exclude_names ) ) {
			return false;
		}

		foreach ( $this->exclude_paths as $ex ) {
			if ( str_contains( $pt, $ex ) ) {
				return false;
			}
		}

		return true;
	}
}
