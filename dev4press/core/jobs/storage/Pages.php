<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\JobError;

/** Bounded, append-only pages addressed by collection and page number. */
final class Pages {
	public const RECORDS = 50;
	public const BYTES = 65536;
	public const ACTIVITY_PAGES = 16;

	/** Append whole records and publish the updated page bounds through the header. */
	public static function append( OptionTransaction $tx, string $prefix, array $bounds, array $records, bool $activity = false ) : array {
		if ( ! array_is_list( $records ) || count( $records ) > 1000 ) {
			throw new JobError( 'invalid_payload', 'A step may append at most 1,000 records per collection.' );
		}
		if ( ! $records ) {
			return $bounds;
		}

		$page = max( 0, $bounds['pages'] - 1 );
		$items = $tx->read( $prefix . $page ) ?? array();
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) ) {
				throw new JobError( 'invalid_payload', 'Job records must contain primitive fields.' );
			}
			if ( $activity ) {
				$record['sequence'] = $bounds['count'] + 1;
			}
			self::fields( $record, self::BYTES - 2 );
			$next = array_merge( $items, array( $record ) );
			if ( count( $next ) > self::RECORDS || strlen( OptionTransaction::encode( $next ) ) > self::BYTES ) {
				$tx->write( $prefix . $page, $items );
				++$page;
				$next = array( $record );
			}
			$items = $next;
			++$bounds['count'];
		}
		$tx->write( $prefix . $page, $items );
		$bounds['pages'] = $page + 1;

		if ( $activity ) {
			$first = max( 0, $bounds['pages'] - self::ACTIVITY_PAGES );
			for ( $old = $bounds['first']; $old < $first; ++$old ) {
				$tx->delete( $prefix . $old );
			}
			$bounds['first'] = $first;
		}

		return $bounds;
	}

	/** Reject objects and oversized payloads before the transaction publishes them. */
	public static function fields( array $fields, int $bytes = 32768 ) : array {
		if ( strlen( OptionTransaction::encode( $fields ) ) > $bytes ) {
			throw new JobError( 'invalid_payload', 'A job record exceeds its storage limit.' );
		}
		$pending = array( $fields );
		while ( $pending ) {
			foreach ( array_pop( $pending ) as $value ) {
				if ( is_array( $value ) ) {
					$pending[] = $value;
				} elseif ( ! is_scalar( $value ) && $value !== null ) {
					throw new JobError( 'invalid_payload', 'Job data must contain primitive fields.' );
				}
			}
		}

		return $fields;
	}
}
