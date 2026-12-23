<?php
/**
 * One Stripe payment pays for one order, on the checkout page's payment form.
 *
 * The browser sends the payment's ID with the order, so a visitor can send the ID of a payment
 * that already paid for something else, or write it a little differently (pi_123#a) to look new.
 *
 * Nothing reaches Stripe. The stand-in below answers for the web address it is really asked for,
 * the way Stripe does: anything after a # never leaves the site, and an ID it doesn't know is an
 * error. Helpers are in order-finish-guest-helpers.php.
 */

$t = 'SPC_Totals_Test';

// A cart of 25.00 placed with Stripe, with the visit holding this payment ID.
$stripe_reuse_place = function ( $intent_id ) use ( $t, $finish_guest_stripe_use ) {
	$finish_guest_stripe_use( 'inline' );
	$stripe   = sunshine_get_payment_method_by_id( 'stripe' );
	$property = new ReflectionProperty( $stripe, 'payment_confirmed' );
	$property->setAccessible( true );
	$property->setValue( $stripe, false );
	$property = new ReflectionProperty( $stripe, 'payment_intent_id' );
	$property->setAccessible( true );
	$property->setValue( $stripe, $intent_id );
	SPC()->session->set( 'stripe_payment_intent_id', $intent_id );
	SPC()->session->set( 'checkout_order_id', '' );
	SPC()->session->set( 'cart', '' );
	SPC()->cart = new SPC_Cart();
	$t::add( $t::product( 25, array( 'taxable' => false ) ) );
	$t::calculate();
	$offline = function () {
		return new WP_Error( 'spc_totals_offline', 'The totals tests never reach outside services' );
	};
	add_filter( 'pre_http_request', $offline, PHP_INT_MAX );
	try {
		return $t::place_order( 'stripe' );
	} finally {
		remove_filter( 'pre_http_request', $offline, PHP_INT_MAX );
	}
};

// Orders in a test are made in the same second, so date the first one five minutes back.
$stripe_reuse_earlier = function ( $order ) {
	wp_update_post(
		array(
			'ID'            => $order->get_id(),
			'post_date'     => wp_date( 'Y-m-d H:i:s', time() - 300 ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 300 ),
		)
	);
};

// The browser sends the order in with $posted as the payment ID. Stripe knows the payments in
// $paid (25.00 USD each, succeeded): ID => metadata. Returns the order's status after.
$stripe_reuse_submit = function ( $order, $posted, $paid ) use ( $finish_guest_run ) {
	$finish_guest_run(
		'Stripe checkout with ' . $posted,
		$order->get_id(),
		function () {
			SPC()->cart->process_order();
		},
		array(
			'guest' => false,
			'post'  => array( 'stripe_payment_intent_id' => $posted ),
			'reply' => function ( $request ) use ( $paid ) {
				$id = rawurldecode( basename( $request['path'] ) );
				if ( 'api.stripe.com' !== $request['host'] || ! isset( $paid[ $id ] ) ) {
					return array( 404, array( 'error' => array( 'message' => 'No such payment_intent' ) ) );
				}
				return array(
					200,
					array(
						'id'              => $id,
						'status'          => 'succeeded',
						'amount'          => 2500,
						'amount_received' => 2500,
						'currency'        => 'usd',
						'metadata'        => $paid[ $id ],
					),
				);
			},
		)
	);
	return sunshine_get_order( $order->get_id() )->get_status();
};

foreach ( array( '', '#a', '?a=1', '/', '%23a', '/../pi_spcpaid' ) as $stripe_reuse_ending ) {
	$t::test(
		'Stripe payment form: a payment that paid for one order is refused for the next, sent as pi_spcpaid' . $stripe_reuse_ending,
		function () use ( $t, $stripe_reuse_place, $stripe_reuse_submit, $stripe_reuse_ending ) {
			$first = $stripe_reuse_place( 'pi_spcpaid' );
			$t::same( 'new', $stripe_reuse_submit( $first, 'pi_spcpaid', array( 'pi_spcpaid' => array() ) ), 'the first order is paid' );
			$second = $stripe_reuse_place( 'pi_spcunpaid' );
			$t::same( 'pending', $stripe_reuse_submit( $second, 'pi_spcpaid' . $stripe_reuse_ending, array( 'pi_spcpaid' => array() ) ), 'the second order is not paid' );
		}
	);
}

// The webhook can finish an order while the visitor's session still holds the payment. A second
// order started then holds the same payment ID, and is the newest order that does.
foreach ( array( 'new', 'refunded', 'trash', 'deleted' ) as $stripe_reuse_state ) {
	$t::test(
		'Stripe payment form: a second order in the same visit is refused the payment of the first (first order: ' . $stripe_reuse_state . ')',
		function () use ( $t, $stripe_reuse_place, $stripe_reuse_submit, $stripe_reuse_earlier, $stripe_reuse_state ) {
			$first    = $stripe_reuse_place( 'pi_spcpaid' );
			$first_id = $first->get_id();
			$metadata = array(
				'order_id'   => (string) $first_id,
				'order_name' => $first->get_name(),
			);
			$t::same( 'new', $stripe_reuse_submit( $first, 'pi_spcpaid', array( 'pi_spcpaid' => $metadata ) ), 'the first order is paid' );
			if ( 'refunded' === $stripe_reuse_state ) {
				sunshine_get_order( $first_id )->set_status( 'refunded' );
			} elseif ( 'trash' === $stripe_reuse_state ) {
				$metadata = array(); // The webhook finishes an order without writing its name in Stripe.
				wp_trash_post( $first_id );
			} elseif ( 'deleted' === $stripe_reuse_state ) {
				wp_delete_post( $first_id, true );
			}
			if ( 'deleted' !== $stripe_reuse_state ) {
				$stripe_reuse_earlier( $first );
			}
			$second = $stripe_reuse_place( 'pi_spcpaid' );
			$t::same( 'pending', $stripe_reuse_submit( $second, 'pi_spcpaid', array( 'pi_spcpaid' => $metadata ) ), 'the second order is not paid' );
		}
	);
}

$t::test(
	'Stripe payment form: a late webhook for a used payment does not finish the newer order holding it',
	function () use ( $t, $stripe_reuse_place, $stripe_reuse_submit, $stripe_reuse_earlier, $finish_guest_stripe_event ) {
		$first = $stripe_reuse_place( 'pi_spcpaid' );
		$t::same( 'new', $stripe_reuse_submit( $first, 'pi_spcpaid', array( 'pi_spcpaid' => array() ) ), 'the first order is paid' );
		$stripe_reuse_earlier( $first );
		$second = $stripe_reuse_place( 'pi_spcpaid' );
		$run    = $finish_guest_stripe_event(
			$second->get_id(),
			array(
				'type' => 'payment_intent.succeeded',
				'data' => array(
					'object' => array(
						'id'              => 'pi_spcpaid',
						'status'          => 'succeeded',
						'amount_received' => 2500,
						'currency'        => 'usd',
						'customer'        => 'cus_spcguest',
						'metadata'        => array( 'order_id' => (string) $first->get_id() ),
					),
				),
			)
		);
		$t::same( 200, $run['status'], 'webhook answered' );
		$t::same( 'pending', sunshine_get_order( $second->get_id() )->get_status(), 'the second order is not paid' );
	}
);

// The customer was charged, but the site lost Stripe's last answer, so the first order never
// finished. Trying again makes a new order, which their payment must still pay for.
foreach ( array( 'pending', 'failed', 'cancelled' ) as $stripe_reuse_state ) {
	$t::test(
		'Stripe payment form: a payment whose first order never finished still pays for the second try (first order: ' . $stripe_reuse_state . ')',
		function () use ( $t, $stripe_reuse_place, $stripe_reuse_submit, $stripe_reuse_earlier, $stripe_reuse_state ) {
			$first    = $stripe_reuse_place( 'pi_spcpaid' );
			$metadata = array(
				'order_id'   => (string) $first->get_id(),
				'order_name' => $first->get_name(),
			);
			sunshine_get_order( $first->get_id() )->set_status( $stripe_reuse_state );
			$stripe_reuse_earlier( $first );
			$second = $stripe_reuse_place( 'pi_spcpaid' );
			$t::same( 'new', $stripe_reuse_submit( $second, 'pi_spcpaid', array( 'pi_spcpaid' => $metadata ) ), 'the second order is paid' );
		}
	);
}

$finish_guest_tidy( true );
