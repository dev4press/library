<?php
/** @var string $id Panel root ID. */
/** @var array $view Public report prepared by PanelView. */
?>
<section class="d4p-job-panel__activity" data-job-activity aria-labelledby="<?php echo esc_attr( $id . '-activity' ); ?>" <?php echo $view['events'] || $view['truncated'] ? '' : 'hidden'; ?>>
	<h3 id="<?php echo esc_attr( $id . '-activity' ); ?>"><?php esc_html_e( 'Recent activity', 'd4plib' ); ?></h3>
	<p data-job-truncated <?php echo $view['truncated'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Some earlier activity is no longer retained.', 'd4plib' ); ?></p>
	<ol data-job-events>
		<?php foreach ( array_reverse( $view['events'] ) as $event ) { ?>
			<li data-severity="<?php echo esc_attr( $event['severity'] ); ?>">
				<time datetime="<?php echo esc_attr( $event['time']['iso'] ); ?>"><?php echo esc_html( $event['time']['label'] ); ?></time>
				<span>
					<?php if ( $event['level'] !== '' ) { ?>
						<strong><?php echo esc_html( $event['level'] ); ?></strong>
					<?php } ?>
					<?php echo esc_html( $event['message'] ); ?>
				</span>
			</li>
		<?php } ?>
	</ol>
</section>
