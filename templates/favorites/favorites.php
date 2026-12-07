<?php sunshine_action_menu(); ?>

<?php echo sunshine_processing_notice_html( $images ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template output, escaped inside. ?>

<div id="sunshine--image-items" class="sunshine--favorites sunshine--layout--<?php echo esc_attr( SPC()->get_option( 'image_layout', 'standard' ) ); ?> sunshine--col-<?php echo esc_attr( SPC()->get_option( 'columns' ) ); ?>" style="--columns: <?php echo esc_attr( ( ! empty( $cols ) ? $cols : SPC()->get_option( 'columns' ) ) ); ?>;">
	<?php
	foreach ( $images as $image ) {
		sunshine_get_template( 'gallery/image-item', array( 'image' => $image ) );
	}
	?>
</div>
