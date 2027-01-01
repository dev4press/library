<?php
/** @var string $id Panel root ID. */
/** @var \Dev4Press\v57\Core\Jobs\PanelSpec $spec Job display settings. */
/** @var array $view Public report prepared by PanelView. */
/** @var array $data Ajax configuration and initial report. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section id="<?php echo esc_attr( $id ); ?>" class="d4p-job-panel" data-job-panel data-state="<?php echo esc_attr( $view['state'] ); ?>" aria-labelledby="<?php echo esc_attr( $id . '-title' ); ?>">
	<header class="d4p-job-panel__header">
		<h2 id="<?php echo esc_attr( $id . '-title' ); ?>"><?php echo esc_html( $spec->title ); ?></h2>
		<span class="d4p-job-panel__badge">
			<i class="d4p-icon <?php echo esc_attr( $view['icon'] ); ?>" data-job-icon aria-hidden="true"></i>
			<span data-job-state><?php echo esc_html( $view['label'] ); ?></span>
		</span>
	</header>

	<p class="d4p-job-panel__connection" data-job-connection role="status" hidden></p>
	<ul class="d4p-job-panel__messages" data-job-messages <?php echo $view['messages'] ? '' : 'hidden'; ?>>
		<?php foreach ( $view['messages'] as $message ) { ?>
			<li><?php echo esc_html( $message ); ?></li>
		<?php } ?>
	</ul>

	<?php include __DIR__ . '/progress.php'; ?>
	<?php include __DIR__ . '/activity.php'; ?>
	<?php include __DIR__ . '/controls.php'; ?>

	<p class="screen-reader-text" data-job-announcement role="status"></p>
	<script type="application/json" data-job-config><?php
		echo wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE );
	?></script>
</section>
