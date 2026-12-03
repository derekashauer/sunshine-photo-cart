<?php /* translators: %s is the gallery name */ ?>
<h2><?php echo esc_html( sprintf( __( '%s is open for you again', 'sunshine-photo-cart' ), $gallery->get_name() ) ); ?></h2>

<?php
if ( ! empty( $message ) ) {
	echo '<div id="custom-message">' . wp_kses_post( wpautop( $message ) ) . '</div>';
}
?>

<?php /* translators: %s is the date and time the link stops working */ ?>
<p><?php echo esc_html( sprintf( __( 'You can view and order from this gallery until %s. Use this link each time you visit.', 'sunshine-photo-cart' ), $end_date ) ); ?></p>
<p><a href="<?php echo esc_url( $reopen_url ); ?>" class="button"><?php esc_html_e( 'View gallery', 'sunshine-photo-cart' ); ?></a></p>
