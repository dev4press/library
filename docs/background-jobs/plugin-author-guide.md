# Integrating the shared job panel

## Define a job

This example checks a bounded set of attachment IDs for missing metadata. The definition is a singleton. Each run carries its input, progress, and public summary in the contexts supplied to its callbacks.

```php
namespace Example\Jobs;

use Dev4Press\v57\Core\Jobs\Definition;
use Dev4Press\v57\Core\Jobs\PanelSpec;
use Dev4Press\v57\Core\Jobs\Policy;
use Dev4Press\v57\Core\Jobs\StartContext;
use Dev4Press\v57\Core\Jobs\Step;
use Dev4Press\v57\Core\Jobs\WorkContext;

final class AttachmentScan extends Definition {
	public function key(): string {
		return 'example/attachment-scan';
	}

	public function panel(): PanelSpec {
		return new PanelSpec(
			__( 'Attachment scan', 'example' ),
			'upload_files',
			'manage_options',
			__( 'attachment', 'example' ),
			__( 'attachments', 'example' ),
			array( 'missing' => __( 'Missing metadata', 'example' ) )
		);
	}

	public function normalize_args( array $args ): array {
		$ids = array_filter( wp_parse_id_list( $args['ids'] ?? array() ) );

		return array( 'ids' => array_slice( array_values( $ids ), 0, 100 ) );
	}

	public function policy(): Policy {
		// Starting a run captures these limits. Reading metadata is safe to retry.
		return new Policy( batch_size: 1, max_units: 1, replay_safe: true );
	}

	public function initialize( StartContext $start ): Step {
		$checkpoint = array( 'offset' => 0 );
		$total      = count( $start->args['ids'] );
		$changes    = array( 'total' => $total, 'accuracy' => 'exact', 'summary' => array( 'missing' => 0 ) );

		return $total === 0 ? Step::complete( $checkpoint, 0, $changes ) : Step::advance( $checkpoint, 0, $changes );
	}

	public function process( WorkContext $work ): Step {
		$checkpoint = $work->checkpoint();
		$reason     = $work->yield_reason();

		if ( $reason !== null ) {
			return Step::advance( $checkpoint, 0, array( 'yield_reason' => $reason ) );
		}

		$ids     = $work->args['ids'];
		$id      = $ids[ $checkpoint['offset']++ ];
		$missing = ! wp_get_attachment_metadata( $id );
		$summary = $work->summary();
		$changes = array(
			'summary' => array( 'missing' => $summary['missing'] + (int) $missing ),
			'results' => $missing ? array( 'findings' => array( array( 'attachment_id' => $id ) ) ) : array(),
		);

		return $checkpoint['offset'] === count( $ids )
			? Step::complete( $checkpoint, 1, $changes )
			: Step::advance( $checkpoint, 1, $changes );
	}
}
```

A side-effecting unit such as sending a message should use the default `replay_safe: false` unless its delivery system supports idempotency. If the worker loses its lease after sending and before publishing the checkpoint, the same unit may otherwise send twice. When the delivery system supports an idempotency key, derive it from the run ID and a stable unit ID. Keep the key identical on replay.

## Register and render

Register definitions during normal plugin bootstrap, including Ajax and Cron requests. Register the same singleton each time a definition is requested. The registry rejects a second definition that claims the same key.

```php
use Dev4Press\v57\Core\Jobs\Jobs;
use Dev4Press\v57\Core\UI\JobPanel;

add_action( 'init', static function () {
	Jobs::i()->register( AttachmentScan::i() );
	Jobs::i()->register( DocumentScan::i() );
} );

// In the enqueue callback for the plugin's scan screen.
JobPanel::i( $admin )->enqueue();

// In the scan screen's template.
JobPanel::i( $admin )->render( AttachmentScan::i()->key() );
JobPanel::i( $admin )->render( DocumentScan::i()->key() );
```

The standard Start button uses the definition's defaults. For job-specific inputs, call `Jobs::start()` with validated arguments in your own controller. An empty panel discovers runs started elsewhere. A panel showing a finished run stops scheduled polling. Refresh it to discover a later run.

While a run is active, starting the same key again returns the existing reference and effective arguments. For example, two requests to start the attachment scan while its run is queued return the same run ID even if each request supplies a different list of attachments.

## Define the panel

Return a `PanelSpec` from your definition's `panel()` method. Pass localized title and unit names and explicitly choose a viewing and management capability. Management through the panel requires both capabilities. Use the viewing capability again in any results screen that handles a run reference.

Metrics are opt-in. Map a public summary field to a localized label or a callback that receives its value. A callback can return a formatted scalar value. The panel derives a label from the field name when a value formatter is used. Return plain text from presentation callbacks.

Pass activity codes and display-safe parameters with `Step::advance()` or `Step::complete()`. An optional `activity_message` callback receives the code and parameters and returns localized plain text. Returning null displays a label derived from the code.

Provide a `results_url` callback to link to the plugin's results screen. It receives the exact `RunRef` and can return a URL or null. Read paged findings there with `Jobs::results()`. Findings committed by earlier slices remain available during processing and after failure or cancellation, subject to run retention. A results screen can render the same panel pinned to the selected run by calling `render( $key, $run )`.

## Panel behavior

Each render has a unique DOM ID and one browser controller. The controller refreshes the status snapshot, follows activity cursors, and stops polling once a run is terminal and all remaining activity pages have been read. During a disconnect it shows the last good report and refresh time, then resumes on reconnect or when the tab becomes visible.

The browser uses separate authenticated admin Ajax actions for status, start, cancel, and clear. The server derives the site from WordPress and checks each operation against its job capabilities. Reload the page after the WordPress session or panel nonce expires. The panel sends all requests by POST, and status reads leave job execution to the worker.

The panel loads compiled JavaScript and CSS through versioned library handles. Run `npm run test:build` in the library to check TypeScript and regenerate and verify the release assets. Both release and `SCRIPT_DEBUG` requests use the compiled JavaScript.
