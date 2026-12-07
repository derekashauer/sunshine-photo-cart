<?php
/**
 * Order log tests: text a shopper sends can never become HTML on the admin's order screen.
 *
 * A logged-out shopper could post any "error" text to sunshine_checkout_payment_failed, and it
 * was saved into their order's log. The order screen's Log tab printed log entries through
 * wp_kses_post(), which turns "< div id=... class=tagsdiv>" (left alone by sanitize_text_field)
 * back into a real <div>. WordPress's own admin scripts then build HTML from that div's id, so
 * the shopper's script ran in the admin's browser when they opened the order.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/order-log/run.php
 *
 * Creates one test order and deletes it at the end. Sends no email.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_olog_t'] = array(
	'passes'   => 0,
	'failures' => 0,
);
/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param string $detail What was found, shown on failure.
 */
function spc_olog_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_olog_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_olog_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * Thrown in place of the exit at the end of an ajax response.
 */
class SPC_Order_Log_Test_Done extends Exception {}

/**
 * Text of every log entry on an order, joined.
 *
 * @param SPC_Order $order The order.
 * @return string
 */
function spc_olog_text( $order ) {
	return implode( "\n", wp_list_pluck( $order->get_log(), 'comment_content' ) );
}

/**
 * What the order screen's Log tab prints for an order.
 *
 * @param SPC_Order $order The order.
 * @return string
 */
function spc_olog_screen( $order ) {
	if ( ! class_exists( 'SPC_Admin_Order' ) ) {
		include_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/sunshine-order.php';
	}
	ob_start();
	( new SPC_Admin_Order() )->log_tab( $order );
	return ob_get_clean();
}

add_filter( 'pre_wp_mail', '__return_false' );

$attack   = '< div id="x" class="tagsdiv">boom';
$order_id = wp_insert_post(
	array(
		'post_type'   => 'sunshine-order',
		'post_status' => 'publish',
		'post_title'  => 'Order log test',
	)
);
wp_set_object_terms( $order_id, 'pending', 'sunshine-order-status' );
update_post_meta( $order_id, 'payment_method', 'test' );
$order = sunshine_get_order( $order_id );

WP_CLI::log( 'A shopper reports a failed payment' );
SPC()->session->set( 'checkout_order_id', $order_id );
$_POST = array(
	'security'       => wp_create_nonce( 'sunshine-checkout-payment-failed' ),
	'order_id'       => $order_id,
	'payment_method' => 'test',
	'error'          => $attack,
);
$ajax = '__return_true';
$die  = function () {
	return function () {
		throw new SPC_Order_Log_Test_Done();
	};
};
add_filter( 'wp_doing_ajax', $ajax );
add_filter( 'wp_die_ajax_handler', $die );
ob_start();
try {
	sunshine_checkout_payment_failed();
} catch ( SPC_Order_Log_Test_Done $e ) {
	// The handler always ends by sending a JSON response.
}
$response = json_decode( ob_get_clean(), true );
remove_filter( 'wp_doing_ajax', $ajax );
remove_filter( 'wp_die_ajax_handler', $die );
$_POST = array();
SPC()->session->set( 'checkout_order_id', '' );

$order = sunshine_get_order( $order_id );
spc_olog_check( 'the handler still works', ! empty( $response['success'] ), wp_json_encode( $response ) );
spc_olog_check( 'the order is marked failed', 'failed' === $order->get_status(), $order->get_status() );
spc_olog_check( 'the log says the payment failed', false !== strpos( spc_olog_text( $order ), 'Payment failed' ), spc_olog_text( $order ) );
spc_olog_check( 'the shopper\'s text is not saved in the log', false === strpos( spc_olog_text( $order ), 'tagsdiv' ), spc_olog_text( $order ) );

WP_CLI::log( 'Stripe reports a payment error from the browser' );
$stripe = SPC()->payment_methods->get_payment_method_by_id( 'stripe' );
if ( $stripe ) {
	/**
	 * Send a Stripe error from the browser for the order in the session.
	 *
	 * @param SPC_Payment_Method_Stripe $stripe   Stripe.
	 * @param int                       $order_id Order in the session.
	 * @param string                    $message  Error message.
	 */
	$stripe_error = function ( $stripe, $order_id, $message ) {
		SPC()->session->set( 'checkout_order_id', $order_id );
		$_POST = array(
			'security' => wp_create_nonce( 'sunshine_stripe' ),
			'result'   => array( 'error' => array( 'message' => $message ) ),
		);
		$stripe->log_payment();
		$_POST = array();
		SPC()->session->set( 'checkout_order_id', '' );
		return sunshine_get_order( $order_id );
	};

	update_post_meta( $order_id, 'payment_method', 'stripe' );
	wp_set_object_terms( $order_id, 'pending', 'sunshine-order-status' );
	$checked = $stripe_error( $stripe, $order_id, 'Your card was declined. <script>alert(1)</script><b>x</b>' );
	$text    = spc_olog_text( $checked );
	spc_olog_check( 'Stripe\'s message is still logged', false !== strpos( $text, 'Stripe payment error: Your card was declined.' ), $text );
	spc_olog_check( 'tags from the browser are not saved', false === strpos( $text, '<script' ) && false === strpos( $text, '<b>' ), $text );
	spc_olog_check( 'a pending Stripe order is marked failed', 'failed' === $checked->get_status(), $checked->get_status() );

	wp_set_object_terms( $order_id, 'cancelled', 'sunshine-order-status' );
	$checked = $stripe_error( $stripe, $order_id, 'second try on a cancelled order' );
	spc_olog_check( 'a cancelled order is not changed', 'cancelled' === $checked->get_status(), $checked->get_status() );
	spc_olog_check( 'nothing is logged on a cancelled order', false === strpos( spc_olog_text( $checked ), 'second try' ) );

	wp_set_object_terms( $order_id, 'pending', 'sunshine-order-status' );
	update_post_meta( $order_id, 'payment_method', 'test' );
	$checked = $stripe_error( $stripe, $order_id, 'third try on another payment method' );
	spc_olog_check( 'an order paying another way is not changed', 'pending' === $checked->get_status(), $checked->get_status() );
	spc_olog_check( 'nothing is logged on an order paying another way', false === strpos( spc_olog_text( $checked ), 'third try' ) );
	$order = $checked;
} else {
	spc_olog_check( 'the Stripe payment method is loaded', false );
}

WP_CLI::log( 'The Log tab on the order screen' );
// Any log text, from any add-on or gateway, must print as plain text. Write the attack straight
// into the log to check the screen on its own.
$order->add_log( $attack );
$order->add_log( 'Refund has been processed for <span class="sunshine-price"><span class="sunshine-currency-symbol">&#36;</span><span class="sunshine-amount">24.15</span></span>' );
$order->add_log( 'Note with <script>alert(1)</script> and "quotes" & ampersand' );
$screen = spc_olog_screen( $order );
spc_olog_check( 'no div is printed from log text', false === stripos( $screen, '<div' ), $screen );
spc_olog_check( 'the attacker\'s class is not an attribute', false === strpos( $screen, 'class="tagsdiv"' ), $screen );
spc_olog_check( 'no script tag is printed', false === stripos( $screen, '<script' ), $screen );
spc_olog_check( 'a refund line reads as plain text with its price', false !== strpos( $screen, 'Refund has been processed for &#036;24.15' ), $screen );
spc_olog_check( 'the price markup is not shown as raw tags', false === strpos( $screen, 'sunshine-amount' ), $screen );
spc_olog_check( 'quotes and ampersands are shown, escaped once', false !== strpos( $screen, '&quot;quotes&quot; &amp; ampersand' ), $screen );

wp_delete_post( $order_id, true );

$t = $GLOBALS['spc_olog_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
