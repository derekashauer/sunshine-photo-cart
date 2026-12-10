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

// Try to place the order. Returns the total on the order, or the message the customer gets.
$total_changed_try = function () use ( $t ) {
	$t::new_request();
	try {
		return (float) $t::place_order()->get_total();
	} catch ( Exception $e ) {
		return wp_strip_all_tags( html_entity_decode( implode( ' ', (array) SPC()->cart->get_errors() ) ) );
	}
};

$total_changed_orders = function () {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'sunshine-order'" );
};

$t::test(
	'Store credit is used up after the customer saw the total',
	function () use ( $t, $total_changed_try, $total_changed_orders ) {
		$t::option( 'currency', 'USD' );
		$user_id = $t::customer();
		SPC()->customer->update_meta( 'credits', 20 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		sunshine_get_template_html( 'checkout/summary' );
		$t::money( 10.5, SPC()->cart->get_total(), 'total shown' );

		// Another order takes the credit.
		update_user_meta( $user_id, 'sunshine_credits', 0 );
		SPC()->customer = new SPC_Customer( $user_id );

		$before = $total_changed_orders();
		$t::same( 'Your order total changed from $10.50 to $30.50, so you were not charged. Please review your order and try again.', $total_changed_try(), 'order refused' );
		$t::same( $before, $total_changed_orders(), 'no order is saved' );

		// The page reloads and shows the new total.
		sunshine_get_template_html( 'checkout/summary' );
		$t::same( 30.5, $total_changed_try(), 'order goes through at the new total' );
	}
);

$t::test(
	'Nothing changes after the customer saw the total',
	function () use ( $t, $total_changed_try ) {
		$t::customer();
		SPC()->customer->update_meta( 'credits', 20 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		sunshine_get_template_html( 'checkout/summary' );
		$t::same( 10.5, $total_changed_try(), 'order goes through' );
	}
);

$t::test(
	'Store credit covers the whole order and is used up',
	function () use ( $t, $total_changed_try ) {
		$t::option( 'currency', 'USD' );
		$user_id = $t::customer();
		SPC()->customer->update_meta( 'credits', 30.5 );
		$t::add( $t::product( 30.5 ) );
		SPC()->cart->set_use_credits( true );
		$t::calculate();
		sunshine_get_template_html( 'checkout/summary' );
		update_user_meta( $user_id, 'sunshine_credits', 0 );
		SPC()->customer = new SPC_Customer( $user_id );
		$t::same( 'Your order total changed from $0 to $30.50, so you were not charged. Please review your order and try again.', $total_changed_try(), 'order refused' );
	}
);
