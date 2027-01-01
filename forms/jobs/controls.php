<?php
/** @var array $view Public report prepared by PanelView. */

$buttons = array(
	'start'  => __( 'Start', 'd4plib' ),
	'cancel' => __( 'Cancel', 'd4plib' ),
	'clear'  => __( 'Clear run', 'd4plib' ),
);
?>
<div class="d4p-job-panel__controls">
	<a class="button" data-job-results <?php
		if ( $view['results_url'] ) {
			echo 'href="' . esc_url( $view['results_url'] ) . '"';
		} else {
			echo 'hidden';
		}
	?>><?php esc_html_e( 'View results', 'd4plib' ); ?></a>

	<button type="button" class="button" data-job-refresh hidden><?php esc_html_e( 'Refresh', 'd4plib' ); ?></button>
	<?php foreach ( $buttons as $action => $label ) { ?>
		<button type="button" class="button<?php echo $action === 'start' ? ' button-primary' : ''; ?>" data-job-action="<?php echo esc_attr( $action ); ?>"
			<?php echo in_array( $action, $view['actions'], true ) ? '' : 'hidden'; ?> disabled><?php echo esc_html( $label ); ?></button>
	<?php } ?>
</div>
