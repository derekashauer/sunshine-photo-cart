<?php /* translators: %s is the order name */ ?>
<h2><?php echo esc_html( sprintf( __( 'A comment on %s', 'sunshine-photo-cart' ), $order->get_name() ) ); ?></h2>

<?php
// A Message with [comment] in it shows the comment there instead of in its own box below.
$comment_in_message = ! empty( $message ) && false !== strpos( $message, '[comment]' );
if ( ! empty( $message ) ) {
	// Swap [comment] in before wpautop so the comment keeps its paragraph breaks.
	echo '<div id="custom-message">' . wp_kses_post( wpautop( str_replace( '[comment]', (string) $comment, $message ) ) ) . '</div>';
}
?>

<?php
if ( ! empty( $comment ) && ! $comment_in_message ) {
	echo '<div id="order-comment">' . wp_kses_post( wpautop( $comment ) ) . '</div>';
}
?>

<div id="order-actions">
	<a href="<?php echo esc_url( $order->get_permalink() ); ?>" class="button"><?php esc_html_e( 'View order', 'sunshine-photo-cart' ); ?></a> <?php esc_html_e( 'or reply to this email', 'sunshine-photo-cart' ); ?></a>
</div>
