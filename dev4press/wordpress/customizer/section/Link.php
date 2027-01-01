<?php

namespace Dev4Press\v57\WordPress\Customizer\Section;

use WP_Customize_Section;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Link extends WP_Customize_Section {
	public $type = 'd4p-section-link';

	public $url = '';
	public $backcolor = '';
	public $textcolor = '';

	protected function render() {
		$_back = ! empty( $this->backcolor ) ? esc_attr( $this->backcolor ) : '#ffffff';
		$_text = ! empty( $this->textcolor ) ? esc_attr( $this->textcolor ) : '#555d66';

		?>
        <li id="accordion-section-<?php echo esc_attr( $this->type ); ?>"
                class="d4p-link-section accordion-section control-section control-section-<?php echo esc_attr( $this->id ); ?> cannot-expand">
            <h3 class="d4p-link-section-title" <?php echo ' style="color:' . esc_attr( $_text ) . ';border-left-color:' . esc_attr( $_back ) . ';border-right-color:' . esc_attr( $_back ) . ';"'; ?>>
                <a href="<?php echo esc_url( $this->url ); ?>" rel="noopener"
                        target="_blank"<?php echo ' style="background-color:' . esc_attr( $_back ) . ';color:' . esc_attr( $_text ) . ';"'; ?>><?php echo esc_html( $this->title ); ?></a>
            </h3>
        </li>
		<?php

	}
}
