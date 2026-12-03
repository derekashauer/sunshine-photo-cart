<div class="sunshine--gallery--expires sunshine--gallery--reopened">
	<?php /* translators: %s is the date and time the visitor's reopen link ends */ ?>
	<?php echo esc_html( sprintf( __( 'This gallery is open for you until %s', 'sunshine-photo-cart' ), wp_date( get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ), $end_date ) ) ); ?>
</div>
