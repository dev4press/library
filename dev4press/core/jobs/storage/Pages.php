<?php

namespace Dev4Press\v57\Core\Jobs\Storage;

use Dev4Press\v57\Core\Jobs\JobError;

/**
 * Packs result records and activity events into independently readable WordPress options.
 *
 * Pages enforces per-record and per-page limits. Activity pages receive monotonically increasing event
 * sequences and retire old history. OptionStore commits the pages and their bounds together.
 *
 * @internal
 */
final class Pages {
	/**
	 * Maximum records in a single page.
	 */
	public const RECORDS = 50;
	/**
	 * Maximum JSON-encoded bytes in a single page.
	 */
	public const BYTES = 65536;
	/**
	 * Maximum recent activity pages to retain.
	 */
	public const ACTIVITY_PAGES = 16;

	/**
	 * Append records to a page series and return the new bounds for the run header.
	 *
	 * @param OptionTransaction $tx Active transaction with the job slot locked.
	 * @param string $prefix Option name prefix to which page indices are appended.
	 * @param array{pages: int, count: int, first?: int} $bounds Existing page and record counts, with first retained page for activity.
	 * @param list<array<string, mixed>> $records Records to append in their supplied order.
	 * @param bool $activity Whether to assign activity sequences and retire old pages.
	 *
	 * @return array{pages: int, count: int, first?: int} Updated page bounds and total record count.
	 * @throws JobError If any record or the batch exceeds storage limits or contains unsupported values.
	 */
	public static function append( OptionTransaction $tx, string $prefix, array $bounds, array $records, bool $activity = false ): array {
		if ( ! array_is_list( $records ) || count( $records ) > 1000 ) {
			throw new JobError( 'invalid_payload', 'A step may append at most 1,000 records per collection.' );
		}
		if ( ! $records ) {
			return $bounds;
		}

		$page  = max( 0, $bounds['pages'] - 1 );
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
				++ $page;
				$next = array( $record );
			}
			$items = $next;
			++ $bounds['count'];
		}
		$tx->write( $prefix . $page, $items );
		$bounds['pages'] = $page + 1;

		if ( $activity ) {
			$first = max( 0, $bounds['pages'] - self::ACTIVITY_PAGES );
			for ( $old = $bounds['first']; $old < $first; ++ $old ) {
				$tx->delete( $prefix . $old );
			}
			$bounds['first'] = $first;
		}

		return $bounds;
	}

	/**
	 * Validate that a payload contains persistable primitive fields within its byte limit.
	 *
	 * @param array<mixed> $fields Fields to validate, with nested arrays allowed.
	 * @param int $bytes Maximum length of the JSON-encoded fields.
	 *
	 * @return array<mixed> The supplied fields after validation.
	 * @throws JobError If the fields exceed the byte limit or contain unsupported values.
	 */
	public static function fields( array $fields, int $bytes = 32768 ): array {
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
