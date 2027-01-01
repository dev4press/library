<?php

namespace Dev4Press\v57\Core\Jobs;

use Closure;

/**
 * Projects an authorized report into localized plain text and public data.
 *
 * The PHP templates and the Ajax controller use this same presentation for every run state.
 *
 * @internal
 */
final class PanelView {
	/**
	 * Build the versioned panel snapshot.
	 *
	 * @param PanelSpec $spec Job title, labels, and display callbacks.
	 * @param Report|null $report Authorized activity page and status, or null when empty.
	 * @param bool $pinned Whether the panel is tied to one historical run.
	 * @return array<string, mixed> Public data for the templates and browser.
	 */
	public static function report( PanelSpec $spec, ?Report $report, bool $pinned ): array {
		$status = $report?->status;
		$state  = $status?->state ?? ( $pinned ? 'unavailable' : 'empty' );
		[ $label, $icon ] = self::state( $state );
		$actions = $report?->actions ?? ( ! $pinned && current_user_can( $spec->manage_capability ) ? array( 'start' ) : array() );
		$results = $status && $spec->results_url ? ( $spec->results_url )( $status->run ) : '';

		return array(
			'schema'             => 1,
			'run_id'             => $status?->run->id,
			'revision'           => $status?->revision ?? 0,
			'state'              => $state,
			'label'              => $label,
			'icon'               => $icon,
			'terminal'           => $status?->terminal() ?? $pinned,
			'phase'              => $status?->phase,
			'processed'          => $status?->processed ?? 0,
			'total'              => $status?->total,
			'accuracy'           => $status?->accuracy,
			'progress'           => $status ? self::progress( $status, $spec ) : null,
			'times'              => array(
				'started'   => self::date( $status?->started_at ),
				'progress'  => self::date( $status?->last_progress_at ),
				'heartbeat' => self::date( $status?->heartbeat_at ),
				'finished'  => self::date( $status?->finished_at ),
				'retry'     => self::date( $state === 'retry_wait' ? $status->due_at : null ),
				'refreshed' => self::date( time() ),
			),
			'metrics'            => self::metrics( $spec, $report?->metrics ?? array() ),
			'actions'            => $pinned ? array_values( array_diff( $actions, array( 'start' ) ) ) : $actions,
			'retry_attempts'     => $status?->attempts ?? 0,
			'error'              => isset( $status->error ) ? array_intersect_key( $status->error, array_flip( array( 'code', 'message', 'phase', 'attempt' ) ) ) : null,
			'messages'           => self::messages( $status ),
			'results_url'        => esc_url_raw( is_string( $results ) ? $results : '', array( 'http', 'https' ) ),
			'events'             => array_map( static fn( array $event ) => self::event( $event, $spec ), $report?->events ?? array() ),
			'next'               => $report?->next ?? 0,
			'more'               => $report?->more ?? false,
			'truncated'          => $report?->truncated ?? false,
		);
	}

	/**
	 * Choose a visible label and a library icon for a lifecycle state.
	 *
	 * @param string $state Committed state or panel placeholder.
	 * @return array{string, string} Localized label and icon class.
	 */
	private static function state( string $state ): array {
		return match ( $state ) {
			'queued'      => array( __( 'Queued', 'd4plib' ), 'd4p-ui-clock' ),
			'running'     => array( __( 'Running', 'd4plib' ), 'd4p-ui-play' ),
			'retry_wait'  => array( __( 'Retrying', 'd4plib' ), 'd4p-ui-hourglass' ),
			'cancelling'  => array( __( 'Cancelling', 'd4plib' ), 'd4p-ui-hourglass' ),
			'cancelled'   => array( __( 'Cancelled', 'd4plib' ), 'd4p-ui-ban' ),
			'completed'   => array( __( 'Completed', 'd4plib' ), 'd4p-ui-check' ),
			'failed'      => array( __( 'Failed', 'd4plib' ), 'd4p-ui-exclamation' ),
			'unavailable' => array( __( 'Run unavailable', 'd4plib' ), 'd4p-ui-ban' ),
			default       => array( __( 'No run yet', 'd4plib' ), 'd4p-ui-clock' ),
		};
	}

	/**
	 * Format the processed count and calculate the progress bar value.
	 *
	 * @param RunStatus $status Committed progress.
	 * @param PanelSpec $spec Localized unit labels.
	 * @return array{text: string, percent: int|null, percent_label: string} Display progress.
	 */
	private static function progress( RunStatus $status, PanelSpec $spec ): array {
		$count = number_format_i18n( $status->processed );
		$units = ( $status->total ?? $status->processed ) === 1 ? $spec->unit : $spec->units;

		if ( $status->total === null ) {
			/* translators: 1: processed count, 2: unit label. */
			$text = sprintf( __( '%1$s %2$s processed', 'd4plib' ), $count, $units );

			return array( 'text' => $text, 'percent' => null, 'percent_label' => '' );
		}

		$total = number_format_i18n( $status->total );
		$text  = $status->accuracy === 'estimated'
			/* translators: 1: processed count, 2: estimated total, 3: unit label. */
			? sprintf( __( '%1$s of about %2$s %3$s processed', 'd4plib' ), $count, $total, $units )
			/* translators: 1: processed count, 2: total count, 3: unit label. */
			: sprintf( __( '%1$s of %2$s %3$s processed', 'd4plib' ), $count, $total, $units );
		$percent = $status->total > 0 ? (int) min( 100, floor( ( $status->processed / $status->total ) * 100 ) ) : 0;
		$percent = $status->state === 'completed' ? 100 : $percent;

		return array(
			'text'          => $text,
			'percent'       => $percent,
			/* translators: %s: localized percentage number. */
			'percent_label' => sprintf( __( '%s%%', 'd4plib' ), number_format_i18n( $percent ) ),
		);
	}

	/**
	 * Convert public metric values into display rows.
	 *
	 * @param PanelSpec $spec Metric labels and formatters.
	 * @param array<string, mixed> $metrics Formatted public metric values from Jobs.
	 * @return list<array{label: string, value: string}> Display rows.
	 */
	private static function metrics( PanelSpec $spec, array $metrics ): array {
		$rows = array();

		foreach ( $metrics as $field => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$label = $spec->metrics[ $field ];
			$rows[] = array(
				'label' => $label instanceof Closure ? self::label( $field ) : $label,
				'value' => match ( true ) {
					is_bool( $value ) => $value ? __( 'Yes', 'd4plib' ) : __( 'No', 'd4plib' ),
					is_int( $value )  => number_format_i18n( $value ),
					default           => (string) $value,
				},
			);
		}

		return $rows;
	}

	/**
	 * Build a plain-text activity row without exposing raw event parameters.
	 *
	 * @param array $event Committed activity event.
	 * @param PanelSpec $spec Optional activity-message callback.
	 * @return array<string, mixed> Public activity row.
	 */
	private static function event( array $event, PanelSpec $spec ): array {
		$message = $spec->activity_message ? ( $spec->activity_message )( $event['code'], $event['params'] ) : null;

		return array(
			'sequence' => $event['sequence'],
			'severity' => $event['severity'],
			'level'    => match ( $event['severity'] ) {
				'error'   => __( 'Error', 'd4plib' ),
				'warning' => __( 'Warning', 'd4plib' ),
				default   => '',
			},
			'code'     => $event['code'],
			'time'     => self::date( $event['at'] ),
			'message'  => $message ?? self::label( $event['code'] ),
		);
	}

	/**
	 * Provide a readable fallback for an identifier without a display label.
	 *
	 * @param string $field Stable metric or activity identifier.
	 * @return string Plain-text label.
	 */
	private static function label( string $field ): string {
		return ucfirst( str_replace( array( '_', '-', '.' ), ' ', $field ) );
	}

	/**
	 * Format a timestamp in the site's time zone and date/time formats.
	 *
	 * @param int|null $timestamp Unix timestamp.
	 * @return array{iso: string, label: string}|null Machine value and display label.
	 */
	private static function date( ?int $timestamp ): ?array {
		if ( $timestamp === null ) {
			return null;
		}

		return array(
			'iso'   => gmdate( DATE_ATOM, $timestamp ),
			'label' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ),
		);
	}

	/**
	 * Produce visible diagnostics for a run and its delivery.
	 *
	 * @param RunStatus|null $status Committed run status, if any.
	 * @return list<string> Localized diagnostics and any public work error.
	 */
	private static function messages( ?RunStatus $status ): array {
		$messages = array();

		if ( isset( $status->error['message'] ) ) {
			$messages[] = $status->error['message'];
		}

		if ( $status?->state === 'retry_wait' && $status->attempts > 0 ) {
			/* translators: %s: number of consecutive work errors. */
			$messages[] = sprintf( __( 'Consecutive errors: %s', 'd4plib' ), number_format_i18n( $status->attempts ) );
		}

		if ( $status?->dispatch_error ) {
			$messages[] = __( 'The last worker dispatch failed. Recovery will check for pending work.', 'd4plib' );
		}

		if ( $status?->notification_error ) {
			$messages[] = __( 'A completion notification could not be delivered.', 'd4plib' );
		}

		return $messages;
	}
}
