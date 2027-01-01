<?php
/** @var string $id Panel root ID. */
/** @var array $view Public report prepared by PanelView. */

$progress = $view['progress'];
$labels   = array(
	'started'   => __( 'Started', 'd4plib' ),
	'progress'  => __( 'Last progress', 'd4plib' ),
	'heartbeat' => __( 'Worker heartbeat', 'd4plib' ),
	'finished'  => __( 'Finished', 'd4plib' ),
	'retry'     => __( 'Next retry', 'd4plib' ),
	'refreshed' => __( 'Last refreshed', 'd4plib' ),
);
?>
<div data-job-progress <?php echo $progress === null ? 'hidden' : ''; ?>>
	<div class="d4p-job-panel__progress-label">
		<span id="<?php echo esc_attr( $id . '-progress' ); ?>" data-job-count><?php echo esc_html( $progress['text'] ?? '' ); ?></span>
		<span data-job-percent><?php echo esc_html( $progress['percent_label'] ?? '' ); ?></span>
	</div>
	<progress max="100" aria-labelledby="<?php echo esc_attr( $id . '-progress' ); ?>" <?php
		if ( isset( $progress['percent'] ) ) {
			echo 'value="' . esc_attr( (string) $progress['percent'] ) . '"';
		} elseif ( $view['terminal'] ) {
			echo 'hidden';
		}
	?>></progress>
</div>

<dl class="d4p-job-panel__details" data-job-metrics <?php echo $view['metrics'] ? '' : 'hidden'; ?>>
	<?php foreach ( $view['metrics'] as $metric ) { ?>
		<div>
			<dt><?php echo esc_html( $metric['label'] ); ?></dt>
			<dd><?php echo esc_html( $metric['value'] ); ?></dd>
		</div>
	<?php } ?>
</dl>

<dl class="d4p-job-panel__details">
	<?php foreach ( $labels as $name => $label ) { ?>
		<?php $time = $view['times'][ $name ]; ?>
		<div data-job-time="<?php echo esc_attr( $name ); ?>" <?php echo $time === null ? 'hidden' : ''; ?>>
			<dt><?php echo esc_html( $label ); ?></dt>
			<dd><time <?php
				if ( $time !== null ) {
					echo 'datetime="' . esc_attr( $time['iso'] ) . '"';
				}
			?>><?php echo esc_html( $time['label'] ?? '' ); ?></time></dd>
		</div>
	<?php } ?>
</dl>
