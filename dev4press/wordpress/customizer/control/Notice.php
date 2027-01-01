<?php

namespace Dev4Press\v57\WordPress\Customizer\Control;

use Dev4Press\v57\Core\Quick\KSES;
use Dev4Press\v57\WordPress\Customizer\Control;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Notice extends Control {
	public $type = 'd4p-ctrl-notice';

	protected function render_content() {
		?>
        <div class="d4p-notice-ctrl">
			<?php if ( ! empty( $this->label ) ) { ?>
                <span class="customize-control-title"><?php echo esc_html( $this->label ); ?></span>
			<?php } ?>
			<?php if ( ! empty( $this->description ) ) { ?>
                <span class="customize-control-description"><?php echo KSES::standard( $this->description );  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped  ?></span>
			<?php } ?>
        </div>
		<?php
	}
}
