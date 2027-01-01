<?php

namespace Dev4Press\v57\WordPress\Customizer\Control;

use Dev4Press\v57\WordPress\Customizer\Control;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Slider extends Control {
	public $type = 'd4p-ctrl-slider';

	protected function render_content() {
		?>
        <div class="d4p-slider-ctrl">
            <span class="customize-control-title"><?php echo esc_html( $this->label ); ?></span>
            <input type="number"
                    id="<?php echo esc_attr( $this->id ); ?>"
                    name="<?php echo esc_attr( $this->id ); ?>"
                    value="<?php echo esc_attr( $this->value() ); ?>"
                    class="customize-control-slider-value" <?php $this->link(); ?> />
            <div class="slider" slider-min-value="<?php echo esc_attr( $this->input_attrs['min'] ); ?>"
                    slider-max-value="<?php echo esc_attr( $this->input_attrs['max'] ); ?>"
                    slider-step-value="<?php echo esc_attr( $this->input_attrs['step'] ); ?>"></div>
            <span class="slider-reset dashicons dashicons-image-rotate"
                    slider-reset-value="<?php echo esc_attr( $this->default_value() ); ?>"></span>

			<?php if ( ! empty( $this->description ) ) { ?>
                <span class="customize-control-description"><?php echo wp_kses_post( $this->description ); ?></span>
			<?php } ?>
        </div>
		<?php

	}
}
