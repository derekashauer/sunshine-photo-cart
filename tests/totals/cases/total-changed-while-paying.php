<?php
/**
 * The total goes up while the customer is paying.
 *
 * The card form (or PayPal window) is opened for the total on the page. When store credit or a code
 * was used up by another order since then, saving the order with the new total and then taking the
 * old payment left the customer charged, with an order that stayed on Pending Payment and no
 * receipt. The order has to be refused before any payment is taken, and go through once the
 * customer has seen the new total.
 */

$t = 'SPC_Totals_Test';

// Open the payment step. Place Order sends the total that's on the page.
$total_changed_open_page = function () {
	preg_match( '/id="sunshine--checkout--total-shown" value="([^"]*)"/', sunshine_get_template_html( 'checkout/summary' ), $match );
	$_POST['total_shown'] = $match ? $match[1] : null;
};

// Try to place the order. Returns the total on the order, or the message the customer gets.
$total_changed_try = function () use ( $t ) {
	$t::new_request();
	try {
		$result = (float) $t::place_order()->get_total();
	} catch ( Exception $e ) {
		$result = wp_strip_all_tags( html_entity_decode( implode( ' ', (array) SPC()->cart->get_errors() ) ) );
	}
	unset( $_POST['total_shown'] );
	return $result;
};

$total_changed_orders = function () {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sunshine-order'" );
};

$t::test(
	'Store credit is used up after the customer saw the total',
	function () use ( $t, $total_changed_open_page, $total_changed_try, $total_changed_orders ) {
		$t::option( 'currency', 'USD' );
		$user_id = $t::customer();
		SPC()->customer->update_meta( 'credits', 20 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		$total_changed_open_page();
		$t::money( 10.5, SPC()->cart->get_total(), 'total shown' );

		// Another order takes the credit.
		update_user_meta( $user_id, 'sunshine_credits', 0 );
		SPC()->customer = new SPC_Customer( $user_id );

		$before = $total_changed_orders();
		$t::same( 'Your order total changed from $10.50 to $30.50, so you were not charged. Please review your order and try again.', $total_changed_try(), 'order refused' );
		$t::same( $before, $total_changed_orders(), 'no order is saved' );

		// The page reloads and shows the new total.
		$total_changed_open_page();
		$t::same( 30.5, $total_changed_try(), 'order goes through at the new total' );
	}
);

$t::test(
	'Nothing changes after the customer saw the total',
	function () use ( $t, $total_changed_open_page, $total_changed_try ) {
		$t::customer();
		SPC()->customer->update_meta( 'credits', 20 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		$total_changed_open_page();
		$t::same( 10.5, $total_changed_try(), 'order goes through' );
	}
);

$t::test(
	'Store credit covers the whole order and is used up',
	function () use ( $t, $total_changed_open_page, $total_changed_try ) {
		$t::option( 'currency', 'USD' );
		$user_id = $t::customer();
		SPC()->customer->update_meta( 'credits', 30.5 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		$total_changed_open_page();
		update_user_meta( $user_id, 'sunshine_credits', 0 );
		SPC()->customer = new SPC_Customer( $user_id );
		$t::same( 'Your order total changed from $0 to $30.50, so you were not charged. Please review your order and try again.', $total_changed_try(), 'order refused' );
	}
);

$t::test(
	'The cart changes in another tab, which opens checkout too',
	function () use ( $t, $total_changed_open_page, $total_changed_try ) {
		$t::option( 'currency', 'USD' );
		$t::customer();
		$t::add( $t::product( 10.5 ) );
		$t::calculate();
		$total_changed_open_page();
		$first_tab = $_POST['total_shown'];

		$t::add( $t::product( 20 ) );
		$t::calculate();
		$total_changed_open_page();

		$_POST['total_shown'] = $first_tab;
		$t::same( 'Your order total changed from $10.50 to $30.50, so you were not charged. Please review your order and try again.', $total_changed_try(), 'the first tab is refused' );
		$total_changed_open_page();
		$t::same( 30.5, $total_changed_try(), 'order goes through at the new total' );
	}
);

$t::test(
	'The payment went through but the page never heard, and the customer clicks again',
	function () use ( $t, $total_changed_open_page, $total_changed_try ) {
		$t::option( 'currency', 'USD' );
		$user_id = $t::customer();
		SPC()->customer->update_meta( 'credits', 20 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		$total_changed_open_page();
		$page = $_POST['total_shown'];
		$t::same( 10.5, $total_changed_try(), 'order is saved' );

		// The payment company's own message marks it paid, which spends the credit.
		sunshine_get_order( SPC()->session->get( 'checkout_order_id' ) )->set_status( 'new' );
		update_user_meta( $user_id, 'sunshine_credits', 0 );
		SPC()->customer = new SPC_Customer( $user_id );

		$_POST['total_shown'] = $page;
		$message              = $total_changed_try();
		$t::same( true, false !== strpos( $message, 'your order has already been marked as paid' ), 'they are told it is paid: ' . $message );
		$t::same( false, strpos( $message, 'you were not charged' ), 'and not that they were not charged' );
	}
);
