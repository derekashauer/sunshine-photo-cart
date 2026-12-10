<?php
/**
 * The payment checks in the core plugin: PayPal, Square and PayPal (Legacy).
 *
 * Rule for every gateway: an order is only marked paid when the gateway says the money came in,
 * for the whole order total, in the store's currency, to the store's own account, for this
 * order. Anything else leaves the order "pending" so the photographer can look at it.
 *
 * Helpers are in underpaid-checks-helpers.php. Nothing reaches PayPal or Square.
 */

$t = 'SPC_Totals_Test';

/*
 * PayPal. The PayPal button creates a PayPal order and the customer approves it. When the order
 * is submitted, Sunshine captures the PayPal order and checks what PayPal captured
 * (SPC_Payment_Method_PayPal::process_payment).
 */

$underpaid_paypal_use = function () use ( $underpaid_settings ) {
	$underpaid_settings(
		array(
			'paypal_active'            => 1,
			'paypal_mode'              => 'test',
			'paypal_client_id_sandbox' => 'spctotals-client',
			'paypal_secret_sandbox'    => 'spctotals-secret',
			'paypal_fee'               => 'none',
		)
	);
};

// What PayPal answers when Sunshine captures an approved PayPal order. PayPal calls its order
// COMPLETED as soon as a capture exists, even a capture it is still holding ($capture_status
// PENDING, with the reason in status_details) or one that was declined.
$underpaid_paypal_capture = function ( $value, $currency = 'USD', $capture_status = 'COMPLETED', $paypal_order_id = 'SPCPPORDER', $capture_id = 'SPCCAPTURE' ) {
	$capture = array(
		'id'     => $capture_id,
		'status' => $capture_status,
		'amount' => array(
			'currency_code' => $currency,
			'value'         => $value,
		),
	);
	if ( 'COMPLETED' === $capture_status ) {
		// PayPal only says what the seller receives once the money is taken.
		$capture['seller_receivable_breakdown'] = array(
			'gross_amount' => array(
				'currency_code' => $currency,
				'value'         => $value,
			),
		);
	}
	if ( 'PENDING' === $capture_status ) {
		$capture['status_details'] = array( 'reason' => 'ECHECK' );
	}
	return array(
		'id'             => $paypal_order_id,
		'status'         => 'COMPLETED',
		'purchase_units' => array(
			array(
				'reference_id' => 'default',
				'payments'     => array(
					'captures' => array( $capture ),
				),
			),
		),
	);
};

/**
 * Submit the order after the customer approved PayPal order $paypal_order_id. The checkout
 * remembers which PayPal order it created ($session_id, the same one unless a test says
 * otherwise). PayPal answers the capture with $capture. Returns what was caught.
 */
$underpaid_paypal_submit = function ( $paypal_order_id, $capture, $session_id = null, $reply = null ) use ( $underpaid_submit ) {
	SPC()->session->set( 'paypal_order_id', null === $session_id ? $paypal_order_id : $session_id );
	$_POST['paypal_order_id']       = $paypal_order_id;
	$_POST['paypal_payer_id']       = 'SPCPAYER';
	$_POST['paypal_payment_source'] = 'paypal';
	// A saved access token, so Sunshine doesn't ask PayPal for one.
	$token = function () {
		return 'spctotals-token';
	};
	add_filter( 'pre_transient_sunshine_paypal_token_test', $token );
	add_filter( 'pre_transient_sunshine_paypal_token_live', $token );
	try {
		if ( null === $reply ) {
			$reply = function ( $request ) use ( $paypal_order_id, $capture ) {
				if ( '/v2/checkout/orders/' . $paypal_order_id . '/capture' === $request['path'] ) {
					return array( 201, $capture );
				}
				return null;
			};
		}
		return $underpaid_submit( $reply, 'PayPal capture' );
	} finally {
		unset( $_POST['paypal_order_id'], $_POST['paypal_payer_id'], $_POST['paypal_payment_source'] );
		remove_filter( 'pre_transient_sunshine_paypal_token_test', $token );
		remove_filter( 'pre_transient_sunshine_paypal_token_live', $token );
		SPC()->session->set( 'paypal_order_id', '' );
	}
};

// The order is still waiting for payment: not paid, not finished, no capture saved on it.
$underpaid_paypal_unpaid = function ( $order_id ) use ( $t, $underpaid_fresh, $underpaid_finished ) {
	$saved = $underpaid_fresh( $order_id );
	$t::same( 'pending', $saved->get_status(), 'order still waits for payment' );
	$t::same( false, $underpaid_finished( $saved ), 'order not finished' );
	$t::same( '', (string) $saved->get_meta_value( 'paypal_capture_id' ), 'no PayPal capture saved on the order' );
};

$t::test(
	'PayPal: capturing the full order total completes the order',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		// 100 + 10% tax = 110.
		$order = $underpaid_place( 'paypal', 110 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '110.00' ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$saved = $underpaid_fresh( $order->get_id() );
		$t::same( true, $saved->is_paid(), 'order is paid' );
		$t::same( 'SPCCAPTURE', (string) $saved->get_meta_value( 'paypal_capture_id' ), 'PayPal capture saved on the order' );
	}
);

// The PayPal button made the PayPal order while the cart held one $50 print (55 with tax).
// The customer then added a second print and submitted: the order is 110, PayPal took 55.
$t::test(
	'PayPal: a capture smaller than the order leaves it unpaid',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_paypal_unpaid ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 50 ), 2 );
		$order = $underpaid_place( 'paypal', 110 );
		$run   = $underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '55.00' ) );
		$t::same( 1, count( $run['sent'] ), 'the capture was asked for' );
		$t::same( true, count( (array) SPC()->cart->get_errors() ) > 0, 'checkout shows an error' );
		$underpaid_paypal_unpaid( $order->get_id() );
	}
);

// Seen for real: a second tab added $22 just when the first tab opened PayPal's window, then took
// it out again. The page and the order said 25.30, PayPal took 47.30. Every total on our side
// agreed, so only the amount PayPal was opened for can stop it.
$t::test(
	'PayPal: a window opened while the cart was different takes no money, and the next one pays the same order',
	function () use ( $t, $underpaid_paypal_use, $underpaid_run, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_paypal_unpaid, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$open_window = function () use ( $underpaid_run ) {
			$_REQUEST['security'] = wp_create_nonce( 'sunshine_checkout_paypal_create_order' );
			add_filter( 'wp_doing_ajax', '__return_true' );
			$run = $underpaid_run(
				function () {
					sunshine_get_payment_method_by_id( 'paypal' )->create_order();
				},
				function ( $request ) {
					return '/v2/checkout/orders' === $request['path'] ? array( 201, array( 'id' => 'SPCPPORDER' ) ) : array( 200, array() );
				},
				'PayPal window'
			);
			remove_filter( 'wp_doing_ajax', '__return_true' );
			unset( $_REQUEST['security'] );
			$body = json_decode( end( $run['sent'] )['body'], true );
			return $body['purchase_units'][0]['amount']['value'];
		};

		$t::add( $t::product( 25.3, array( 'taxable' => false ) ) );
		$t::add( $t::product( 22, array( 'taxable' => false ) ) );
		SPC()->cart->set_checkout_data_item( 'payment_method', 'paypal' );
		$t::calculate();
		$t::same( '47.30', $open_window(), 'PayPal is opened for' );

		$keys = array_keys( SPC()->cart->get_cart() );
		SPC()->cart->remove_item( end( $keys ) );
		$order = $underpaid_place( 'paypal', 25.3 );
		$run   = $underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '47.30' ) );
		$t::same( 0, count( $run['sent'] ), 'nothing sent to PayPal' );
		$t::same( array( 'Your cart was changed in another tab, so you were not charged. Please review your order and try again.' ), array_values( (array) SPC()->cart->get_errors() ), 'what the customer is told' );
		$underpaid_paypal_unpaid( $order->get_id() );

		$t::new_request();
		$t::same( '25.30', $open_window(), 'the next window is for' );
		$again = $underpaid_place( 'paypal', 25.3 );
		$t::same( $order->get_id(), $again->get_id(), 'the same order is used' );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '25.30' ) );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
		// Anything left in a guest's session keeps their cookie, and their pages out of the page cache.
		$t::same( true, empty( SPC()->session->get( 'paypal_order_amount' ) ), 'the amount is forgotten once paid' );
	}
);

// 110.00 euros is not 110.00 dollars.
$t::test(
	'PayPal: a capture in another currency leaves the order unpaid',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_paypal_unpaid ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '110.00', 'EUR' ) );
		$t::same( true, count( (array) SPC()->cart->get_errors() ) > 0, 'checkout shows an error' );
		$underpaid_paypal_unpaid( $order->get_id() );
	}
);

// 3 x 19.99 = 59.97, 7.25% tax = 4.3478, so 4.35. Total 64.32, and PayPal captured 64.32.
$t::test(
	'PayPal: odd cents captured in full complete the order',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 7.25 );
		$t::add( $t::product( 19.99 ), 3 );
		$order = $underpaid_place( 'paypal', 64.32 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '64.32' ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// The browser sends the PayPal order ID. One this checkout did not create (another customer's,
// or one from an earlier, cheaper cart) must not be captured and used for this order.
$t::test(
	'PayPal: a PayPal order this checkout did not create is not used',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_paypal_unpaid ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		$run   = $underpaid_paypal_submit( 'SPCPPOTHER', $underpaid_paypal_capture( '110.00' ), 'SPCPPMINE' );
		$t::same( 0, count( $run['sent'] ), 'nothing sent to PayPal' );
		$t::same( true, count( (array) SPC()->cart->get_errors() ) > 0, 'checkout shows an error' );
		$underpaid_paypal_unpaid( $order->get_id() );
	}
);

// $110 with 10% tax inside, 10% off = 99, then a $30 gift card: 69 is left to pay with PayPal.
// The check is against the order total, which is what is left after the gift card.
$t::test(
	'PayPal: prices include tax, discount and gift card: capturing what was left to pay completes the order',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::option( 'price_has_tax', 'yes' );
		$t::add( $t::product( 110 ) );
		$t::discount( 'percent-total', 10 );
		$t::gift_card( 30 );
		$order = $underpaid_place( 'paypal', 69 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '69.00' ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// Yen has no smaller unit: PayPal captures "2200" for a 2200 yen order. 2199 yen is short.
$t::test(
	'PayPal: yen order paid in whole yen, and one yen short',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh, $underpaid_paypal_unpaid, $underpaid_next_order ) {
		$underpaid_paypal_use();
		$t::option( 'currency', 'JPY' );
		$t::option( 'country', 'JP' );
		$t::tax( 10 );
		$product = $t::product( 1000 );
		$t::add( $product, 2 );
		// 2000 + 10% tax = 2200 yen.
		$order = $underpaid_place( 'paypal', 2200 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '2200', 'JPY' ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors for 2200 yen' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'paid in full: order is paid' );

		// The same cart again, a new order, and PayPal took one yen less.
		$underpaid_next_order();
		$t::add( $product, 2 );
		$short = $underpaid_place( 'paypal', 2200 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '2199', 'JPY' ) );
		$underpaid_paypal_unpaid( $short->get_id() );
	}
);

// The order notes on an order, oldest first.
$underpaid_paypal_notes = function ( $order_id ) {
	return wp_list_pluck(
		get_comments(
			array(
				'post_id' => $order_id,
				'type'    => 'sunshine_order_log',
				'order'   => 'ASC',
			)
		),
		'comment_content'
	);
};

// An eCheck, a payment under review, or a currency the PayPal account doesn't hold yet: PayPal
// takes the payment but holds the money (capture PENDING). The order must not be treated as paid:
// no receipt, no store credit or discount use, until the money arrives. Before the fix the
// order went to New here, because only PayPal's order status (COMPLETED) was checked.
$t::test(
	'PayPal: a capture PayPal is still holding leaves the order waiting for payment',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh, $underpaid_finished, $underpaid_paypal_notes, $underpaid_find ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		SPC()->session->set( 'notices', array() );
		wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		try {
			$run = $underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '110.00', 'USD', 'PENDING' ) );
			$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout error, PayPal has the payment' );
			$saved = $underpaid_fresh( $order->get_id() );
			$t::same( 'pending', $saved->get_status(), 'order still waits for payment' );
			$t::same( false, $underpaid_finished( $saved ), 'order not finished: no receipt, store credit or discount use' );
			$t::same( 'SPCCAPTURE', (string) $saved->get_meta_value( 'paypal_capture_id' ), 'PayPal capture saved, for refunds and the PayPal link' );
			$t::same( 'PENDING', (string) $saved->get_meta_value( 'paypal_capture_status' ), 'capture saved as held' );
			$t::same( '1', (string) $saved->get_meta_value( 'paypal_check_payment' ), 'order is on the list for the hourly check' );
			$t::same( true, false !== wp_next_scheduled( 'sunshine_paypal_check_waiting_payments' ), 'hourly check is scheduled' );
			$t::same( 1, count( preg_grep( '/holding payment SPCCAPTURE \(reason: ECHECK\)/', $underpaid_paypal_notes( $order->get_id() ) ) ), 'order note says PayPal is holding it and why' );
			$notices = wp_list_pluck( (array) SPC()->session->get( 'notices' ), 'text' );
			$t::same( 1, count( preg_grep( '/still processing your payment/', $notices ) ), 'customer is told the payment is still processing: ' . wp_json_encode( $notices ) );
			$capture = $underpaid_find( $run['sent'], '#/capture$#', 'POST' );
			$t::same( 'sunshine-capture-SPCPPORDER', isset( $capture['headers']['PayPal-Request-Id'] ) ? $capture['headers']['PayPal-Request-Id'] : null, 'capture sent with a repeat-safe request ID' );
		} finally {
			wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		}
	}
);

$t::test(
	'PayPal: a declined capture leaves the order unpaid and says it was declined',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_paypal_unpaid, $underpaid_paypal_notes ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		$underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '110.00', 'USD', 'DECLINED' ) );
		$t::same( true, count( preg_grep( '/declined/', (array) SPC()->cart->get_errors() ) ) > 0, 'checkout says the payment was declined: ' . wp_json_encode( SPC()->cart->get_errors() ) );
		$underpaid_paypal_unpaid( $order->get_id() );
		$notes = $underpaid_paypal_notes( $order->get_id() );
		$t::same( 1, count( preg_grep( '/SPCCAPTURE was declined \(status DECLINED\)/', $notes ) ), 'order note says it was declined: ' . wp_json_encode( $notes ) );
		$t::same( array(), array_values( preg_grep( '/match/i', $notes ) ), 'no note says the payment does not match' );
	}
);

// PayPal took the money but its answer never reached the site (a timeout). Sunshine asks PayPal
// for the order and finds the capture, instead of telling a customer who paid that it failed.
$t::test(
	'PayPal: a lost capture answer is looked up, and the paid order completes',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		$paid  = $underpaid_paypal_capture( '110.00' );
		$run   = $underpaid_paypal_submit(
			'SPCPPORDER',
			null,
			null,
			function ( $request ) use ( $paid ) {
				if ( '/v2/checkout/orders/SPCPPORDER/capture' === $request['path'] ) {
					return array( 504, '' );
				}
				if ( '/v2/checkout/orders/SPCPPORDER' === $request['path'] && 'GET' === $request['method'] ) {
					return array( 200, $paid );
				}
				return null;
			}
		);
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( 2, count( $run['sent'] ), 'capture, then one lookup' );
		$saved = $underpaid_fresh( $order->get_id() );
		$t::same( true, $saved->is_paid(), 'order is paid' );
		$t::same( 'SPCCAPTURE', (string) $saved->get_meta_value( 'paypal_capture_id' ), 'PayPal capture saved on the order' );
	}
);

// A repeat capture (say the checkout is sent again after a lost answer) gets "already captured"
// from PayPal. Sunshine looks the order up and uses the capture PayPal already has.
$t::test(
	'PayPal: an order PayPal already captured is looked up, and the paid order completes',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		$paid  = $underpaid_paypal_capture( '110.00' );
		$underpaid_paypal_submit(
			'SPCPPORDER',
			null,
			null,
			function ( $request ) use ( $paid ) {
				if ( '/v2/checkout/orders/SPCPPORDER/capture' === $request['path'] ) {
					return array(
						422,
						array(
							'name'    => 'UNPROCESSABLE_ENTITY',
							'details' => array(
								array(
									'issue'       => 'ORDER_ALREADY_CAPTURED',
									'description' => 'Order already captured.If \'intent=CAPTURE\' only one capture per order is allowed.',
								),
							),
						),
					);
				}
				if ( '/v2/checkout/orders/SPCPPORDER' === $request['path'] && 'GET' === $request['method'] ) {
					return array( 200, $paid );
				}
				return null;
			}
		);
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// Once a PayPal payment has paid an order, sending the same PayPal order ID for a second order
// with the same total must not mark that order paid too.
$t::test(
	'PayPal: a PayPal order that already paid one order cannot pay another',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_next_order, $underpaid_paypal_capture, $underpaid_submit, $underpaid_paypal_unpaid, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$product = $t::product( 100, array( 'taxable' => false ) );
		$t::add( $product );
		$first = $underpaid_place( 'paypal', 100 );
		$paid  = $underpaid_paypal_capture( '100.00' );
		$token = function () {
			return 'spctotals-token';
		};
		add_filter( 'pre_transient_sunshine_paypal_token_test', $token );
		$reply = function ( $request ) use ( $paid ) {
			if ( '/v2/checkout/orders/SPCPPORDER/capture' === $request['path'] ) {
				return array( 201, $paid );
			}
			if ( '/v2/checkout/orders/SPCPPORDER' === $request['path'] && 'GET' === $request['method'] ) {
				return array( 200, $paid );
			}
			return null;
		};
		try {
			// The checkout's own PayPal order, approved and captured.
			SPC()->session->set( 'paypal_order_id', 'SPCPPORDER' );
			$_POST['paypal_order_id']       = 'SPCPPORDER';
			$_POST['paypal_payer_id']       = 'SPCPAYER';
			$_POST['paypal_payment_source'] = 'paypal';
			$underpaid_submit( $reply );
			$t::same( true, $underpaid_fresh( $first->get_id() )->is_paid(), 'first order is paid' );

			// Same session, a new order for the same total, and the same PayPal order ID sent again.
			$underpaid_next_order();
			$t::add( $product );
			$second = $underpaid_place( 'paypal', 100 );
			$_POST['paypal_order_id'] = 'SPCPPORDER';
			$run                      = $underpaid_submit( $reply );
			$t::same( 0, count( $run['sent'] ), 'nothing sent to PayPal' );
			$t::same( true, count( (array) SPC()->cart->get_errors() ) > 0, 'checkout shows an error' );
			$underpaid_paypal_unpaid( $second->get_id() );
		} finally {
			unset( $_POST['paypal_order_id'], $_POST['paypal_payer_id'], $_POST['paypal_payment_source'] );
			remove_filter( 'pre_transient_sunshine_paypal_token_test', $token );
			SPC()->session->set( 'paypal_order_id', '' );
		}
	}
);

$t::test(
	'PayPal: when PayPal cannot be reached, the order stays linked to the PayPal order and is checked later',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_unpaid, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		try {
			$underpaid_paypal_submit(
				'SPCPPORDER',
				null,
				null,
				function () {
					return array( 504, '' );
				}
			);
			$errors = (array) SPC()->cart->get_errors();
			$t::same( 1, count( preg_grep( '/check your PayPal account before trying again/', $errors ) ), 'customer is told to check PayPal before paying again: ' . wp_json_encode( $errors ) );
			$underpaid_paypal_unpaid( $order->get_id() );
			$saved = $underpaid_fresh( $order->get_id() );
			$t::same( 'SPCPPORDER', (string) $saved->get_meta_value( 'paypal_order_id' ), 'PayPal order saved on the order' );
			$t::same( '1', (string) $saved->get_meta_value( 'paypal_check_payment' ), 'order is on the list for the hourly check' );
		} finally {
			wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		}
	}
);

// The capture times out on Sunshine's side, and PayPal still shows the order as approved but not
// captured when Sunshine looks right away (PayPal finishes the capture a moment later). The order
// must still be checked later, or that money is never matched to it.
$t::test(
	'PayPal: a capture that errors while the order is still approved is checked again later',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_unpaid, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		try {
			$underpaid_paypal_submit(
				'SPCPPORDER',
				null,
				null,
				function ( $request ) {
					if ( '/v2/checkout/orders/SPCPPORDER/capture' === $request['path'] ) {
						return array( 503, array( 'name' => 'SERVICE_UNAVAILABLE' ) );
					}
					if ( '/v2/checkout/orders/SPCPPORDER' === $request['path'] && 'GET' === $request['method'] ) {
						return array(
							200,
							array(
								'id'     => 'SPCPPORDER',
								'status' => 'APPROVED',
							),
						);
					}
					return null;
				}
			);
			$errors = (array) SPC()->cart->get_errors();
			$t::same( 1, count( preg_grep( '/check your PayPal account before trying again/', $errors ) ), 'customer is told to check PayPal before paying again: ' . wp_json_encode( $errors ) );
			$underpaid_paypal_unpaid( $order->get_id() );
			$t::same( '1', (string) $underpaid_fresh( $order->get_id() )->get_meta_value( 'paypal_check_payment' ), 'order is on the list for the hourly check' );
		} finally {
			wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		}
	}
);

// PayPal refuses the capture and says why. The customer sees PayPal's reason in one sentence.
$t::test(
	'PayPal: a refused capture shows PayPal\'s reason',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_submit, $underpaid_paypal_unpaid, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal', 110 );
		try {
			$underpaid_paypal_submit(
				'SPCPPORDER',
				null,
				null,
				function ( $request ) {
					if ( '/v2/checkout/orders/SPCPPORDER/capture' === $request['path'] ) {
						return array(
							422,
							array(
								'name'    => 'UNPROCESSABLE_ENTITY',
								'details' => array(
									array(
										'issue'       => 'INSTRUMENT_DECLINED',
										'description' => 'The instrument presented  was either declined by the processor or bank, or it can\'t be used for this payment.',
									),
								),
							),
						);
					}
					if ( '/v2/checkout/orders/SPCPPORDER' === $request['path'] && 'GET' === $request['method'] ) {
						return array(
							200,
							array(
								'id'     => 'SPCPPORDER',
								'status' => 'APPROVED',
							),
						);
					}
					return null;
				}
			);
			$t::same( array( 'Failed to capture PayPal payment: The instrument presented  was either declined by the processor or bank, or it can\'t be used for this payment.' ), array_values( (array) SPC()->cart->get_errors() ), 'checkout shows PayPal\'s reason' );
			$underpaid_paypal_unpaid( $order->get_id() );
			$t::same( '', (string) $underpaid_fresh( $order->get_id() )->get_meta_value( 'paypal_check_payment' ), 'not on the check list, PayPal said no money was taken' );
		} finally {
			wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		}
	}
);

// PayPal's answer to the capture was lost, so the order waits for the hourly check with this
// PayPal order saved on it. The customer tries again, which starts a new order, and the same
// PayPal order is sent for it. It must be refused: the hourly check may finish the first order
// with that payment, and one payment must never finish two orders.
$t::test(
	'PayPal: a PayPal order already saved on another order is not used again',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_next_order, $underpaid_paypal_submit, $underpaid_paypal_capture, $underpaid_paypal_unpaid ) {
		$underpaid_paypal_use();
		$product = $t::product( 100, array( 'taxable' => false ) );
		$t::add( $product );
		$first = $underpaid_place( 'paypal', 100 );
		$first->update_meta_value( 'paypal_order_id', 'SPCPPORDER' );
		$first->update_meta_value( 'paypal_check_payment', 1 );

		$underpaid_next_order();
		$t::add( $product );
		$second = $underpaid_place( 'paypal', 100 );
		$run    = $underpaid_paypal_submit( 'SPCPPORDER', $underpaid_paypal_capture( '100.00' ) );
		$t::same( 0, count( $run['sent'] ), 'nothing sent to PayPal' );
		$t::same( 1, count( preg_grep( '/already been processed for a different order/', (array) SPC()->cart->get_errors() ) ), 'checkout says the payment belongs to another order: ' . wp_json_encode( SPC()->cart->get_errors() ) );
		$underpaid_paypal_unpaid( $second->get_id() );
	}
);

// The store switched from dollars to euros while PayPal held a dollar payment for a dollar order.
// When PayPal releases it, it still pays that order: the order's own currency is what counts.
$t::test(
	'PayPal: a held payment still completes its order after the store currency changes',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_paypal_capture, $underpaid_run, $underpaid_fresh ) {
		$underpaid_paypal_use();
		$t::add( $t::product( 100, array( 'taxable' => false ) ) );
		$order = $underpaid_place( 'paypal', 100 );
		$order->update_meta_value( 'paypal_order_id', 'SPCPPEURO' );
		$order->update_meta_value( 'paypal_capture_id', 'SPCCAPEURO' );
		$order->update_meta_value( 'paypal_capture_status', 'PENDING' );
		$order->update_meta_value( 'paypal_check_payment', 1 );
		$t::same( 'USD', (string) $order->get_currency(), 'order was placed in dollars' );
		$t::option( 'currency', 'EUR' );

		$token  = function () {
			return 'spctotals-token';
		};
		$only   = function ( $query ) use ( $order ) {
			if ( 'sunshine-order' === $query->get( 'post_type' ) ) {
				$query->set( 'post__in', array( $order->get_id() ) );
			}
		};
		$paypal = sunshine_get_payment_method_by_id( 'paypal' );
		add_filter( 'pre_transient_sunshine_paypal_token_test', $token );
		add_action( 'pre_get_posts', $only );
		try {
			$underpaid_run(
				function () use ( $paypal ) {
					$paypal->check_waiting_payments();
				},
				function ( $request ) use ( $underpaid_paypal_capture ) {
					if ( 'GET' === $request['method'] && '/v2/checkout/orders/SPCPPEURO' === $request['path'] ) {
						return array( 200, $underpaid_paypal_capture( '100.00', 'USD', 'COMPLETED', 'SPCPPEURO', 'SPCCAPEURO' ) );
					}
					return null;
				},
				'PayPal hourly check after a currency change'
			);
		} finally {
			remove_action( 'pre_get_posts', $only );
			remove_filter( 'pre_transient_sunshine_paypal_token_test', $token );
			wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		}
		$saved = $underpaid_fresh( $order->get_id() );
		$t::same( true, $saved->is_paid(), 'order is paid' );
		$t::same( 'COMPLETED', (string) $saved->get_meta_value( 'paypal_capture_status' ), 'capture saved as taken' );
	}
);

// Three orders PayPal was holding the payment for. An hour later PayPal has taken the money for
// one, turned one down, and still holds the third. A fourth was marked paid by hand meanwhile.
$t::test(
	'PayPal: the hourly check finishes released payments, fails declined ones and keeps waiting on held ones',
	function () use ( $t, $underpaid_paypal_use, $underpaid_place, $underpaid_next_order, $underpaid_paypal_capture, $underpaid_run, $underpaid_fresh, $underpaid_finished, $underpaid_paypal_notes ) {
		$underpaid_paypal_use();
		$waiting = array();
		foreach ( array( 'released', 'declined', 'held', 'by_hand', 'cancelled', 'error', 'other_mode' ) as $name ) {
			$underpaid_next_order();
			$t::add( $t::product( 100, array( 'taxable' => false ) ) );
			$order = $underpaid_place( 'paypal', 100 );
			$order->update_meta_value( 'paypal_order_id', 'SPCPP' . $order->get_id() );
			$order->update_meta_value( 'paypal_capture_id', 'SPCCAP' . $order->get_id() );
			$order->update_meta_value( 'paypal_capture_status', 'PENDING' );
			$order->update_meta_value( 'paypal_check_payment', 1 );
			$waiting[ $name ] = $order;
		}
		$waiting['by_hand']->set_status( 'new' );
		$waiting['cancelled']->set_status( 'cancelled' );
		// Paid through the live PayPal account, while the store is set to sandbox now.
		$waiting['other_mode']->set_mode( 'live' );

		$answers = array(
			'released'   => 'COMPLETED',
			'declined'   => 'DECLINED',
			'held'       => 'PENDING',
			'by_hand'    => 'PENDING',
			'cancelled'  => 'PENDING',
			'other_mode' => 'COMPLETED',
		);
		$reply   = function ( $request ) use ( $waiting, $answers, $underpaid_paypal_capture ) {
			foreach ( $waiting as $name => $order ) {
				if ( 'GET' === $request['method'] && '/v2/checkout/orders/SPCPP' . $order->get_id() === $request['path'] ) {
					if ( 'error' === $name ) {
						// PayPal refuses the login this hour.
						return array(
							401,
							array(
								'error'             => 'invalid_token',
								'error_description' => 'Token signature verification failed',
							),
						);
					}
					return array( 200, $underpaid_paypal_capture( '100.00', 'USD', $answers[ $name ], 'SPCPP' . $order->get_id(), 'SPCCAP' . $order->get_id() ) );
				}
			}
			return null;
		};
		$ids  = array_map(
			function ( $order ) {
				return $order->get_id();
			},
			array_values( $waiting )
		);
		$only = function ( $query ) use ( &$ids ) {
			if ( 'sunshine-order' === $query->get( 'post_type' ) ) {
				$query->set( 'post__in', $ids );
			}
		};
		// A saved access token, so Sunshine doesn't ask PayPal for one.
		$token  = function () {
			return 'spctotals-token';
		};
		$paypal = sunshine_get_payment_method_by_id( 'paypal' );
		add_action( 'pre_get_posts', $only );
		add_filter( 'pre_transient_sunshine_paypal_token_test', $token );
		try {
			$run = $underpaid_run(
				function () use ( $paypal ) {
					$paypal->check_waiting_payments();
				},
				$reply,
				'PayPal hourly check'
			);
			$t::same( 4, count( $run['sent'] ), 'PayPal asked about the four pending orders paid through this PayPal account' );

			$released = $underpaid_fresh( $waiting['released']->get_id() );
			$t::same( 'new', $released->get_status(), 'released: order is New' );
			$t::same( true, $underpaid_finished( $released ), 'released: order finished (receipt, store credit, discount use)' );
			$t::same( 'COMPLETED', (string) $released->get_meta_value( 'paypal_capture_status' ), 'released: capture saved as taken' );
			$t::same( '', (string) $released->get_meta_value( 'paypal_check_payment' ), 'released: off the check list' );

			$declined = $underpaid_fresh( $waiting['declined']->get_id() );
			$t::same( 'failed', $declined->get_status(), 'declined: order is Failed' );
			$t::same( false, $underpaid_finished( $declined ), 'declined: order not finished' );
			$t::same( '', (string) $declined->get_meta_value( 'paypal_check_payment' ), 'declined: off the check list' );
			$t::same( 1, count( preg_grep( '/did not accept payment SPCCAP\d+ \(status DECLINED\)/', $underpaid_paypal_notes( $declined->get_id() ) ) ), 'declined: order note says why' );

			$held = $underpaid_fresh( $waiting['held']->get_id() );
			$t::same( 'pending', $held->get_status(), 'held: order still waits for payment' );
			$t::same( false, $underpaid_finished( $held ), 'held: order not finished' );
			$t::same( '1', (string) $held->get_meta_value( 'paypal_check_payment' ), 'held: still on the check list' );

			$by_hand = $underpaid_fresh( $waiting['by_hand']->get_id() );
			$t::same( 'new', $by_hand->get_status(), 'marked paid by hand: status left alone' );
			$t::same( '', (string) $by_hand->get_meta_value( 'paypal_check_payment' ), 'marked paid by hand: off the check list' );

			$cancelled = $underpaid_fresh( $waiting['cancelled']->get_id() );
			$t::same( 'cancelled', $cancelled->get_status(), 'cancelled by hand: status left alone' );
			$t::same( '', (string) $cancelled->get_meta_value( 'paypal_check_payment' ), 'cancelled by hand: off the check list' );
			$t::same( 1, count( preg_grep( '/stopped checking PayPal for payment\. Check PayPal order SPCPP\d+/', $underpaid_paypal_notes( $cancelled->get_id() ) ) ), 'cancelled by hand: order note says checking stopped and which PayPal order to look at' );

			$error = $underpaid_fresh( $waiting['error']->get_id() );
			$t::same( 'pending', $error->get_status(), 'PayPal error: order still waits for payment' );
			$t::same( '1', (string) $error->get_meta_value( 'paypal_check_payment' ), 'PayPal error: still on the check list for next hour' );

			$other_mode = $underpaid_fresh( $waiting['other_mode']->get_id() );
			$t::same( 'pending', $other_mode->get_status(), 'other PayPal account: order left alone' );
			$t::same( '1', (string) $other_mode->get_meta_value( 'paypal_check_payment' ), 'other PayPal account: still on the check list' );

			// Only the order from the other PayPal account still waits: the hourly job keeps going,
			// so it checks that order once the setting is switched back.
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'sunshine_paypal_check_waiting_payments' );
			foreach ( array( $held, $error ) as $left ) {
				$left->update_meta_value( 'paypal_check_payment', '' );
			}
			$underpaid_run(
				function () use ( $paypal ) {
					$paypal->check_waiting_payments();
				},
				$reply,
				'PayPal hourly check, only the other account left'
			);
			$t::same( true, false !== wp_next_scheduled( 'sunshine_paypal_check_waiting_payments' ), 'hourly check kept while an order from the other PayPal account waits' );

			// Nothing left to check: the hourly job stops itself.
			$other_mode->update_meta_value( 'paypal_check_payment', '' );
			$underpaid_run(
				function () use ( $paypal ) {
					$paypal->check_waiting_payments();
				},
				$reply,
				'PayPal hourly check, nothing left'
			);
			$t::same( false, wp_next_scheduled( 'sunshine_paypal_check_waiting_payments' ), 'hourly check removed once nothing is waiting' );
		} finally {
			remove_action( 'pre_get_posts', $only );
			remove_filter( 'pre_transient_sunshine_paypal_token_test', $token );
			wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
		}
	}
);

/*
 * Square. The checkout charges the card from the server and saves the Square payment ID on the
 * order. When the order is submitted, Sunshine asks Square for that payment and checks it
 * (process_payment, payment_matches_order). Orders still pending later are checked again when
 * the customer reloads the checkout page (check_order_paid) and every 15 minutes
 * (reconcile_pending_orders). Square amounts are in the smallest unit of the currency: cents
 * for dollars, whole yen for yen.
 */

$underpaid_square_use = function () use ( $underpaid_settings ) {
	$underpaid_settings(
		array(
			'square_active'              => 1,
			'square_mode'                => 'test',
			'square_access_token_test'   => 'spctotals-token',
			'square_application_id_test' => 'sandbox-sq0idb-spctotals',
			'square_location_id_test'    => 'LSPCTOTALS',
			'square_fee'                 => 'none',
		)
	);
};

// A Square payment as Square's API returns it. $reference is the order number the payment was
// made for (this order's, unless a test says otherwise).
$underpaid_square_payment = function ( $order, $amount, $currency = 'USD', $reference = null ) {
	return array(
		'payment' => array(
			'id'           => 'sqpay_spc' . $order->get_id(),
			'status'       => 'COMPLETED',
			'amount_money' => array(
				'amount'   => $amount,
				'currency' => $currency,
			),
			'total_money'  => array(
				'amount'   => $amount,
				'currency' => $currency,
			),
			'reference_id' => null === $reference ? substr( (string) $order->get_order_number(), 0, 40 ) : $reference,
			'order_id'     => 'sqorder_spc' . $order->get_id(),
			'location_id'  => 'LSPCTOTALS',
		),
	);
};

// Square answers a look up of payment $payment_id with $payment.
$underpaid_square_reply = function ( $payments ) {
	return function ( $request ) use ( $payments ) {
		foreach ( $payments as $payment ) {
			if ( 'GET' === $request['method'] && '/v2/payments/' . $payment['payment']['id'] === $request['path'] ) {
				return array( 200, $payment );
			}
		}
		return null;
	};
};

// Submit a Square order whose card was charged: the payment ID is on the order, the way the
// checkout's card step saves it.
$underpaid_square_submit = function ( $order, $payment ) use ( $underpaid_submit, $underpaid_square_reply ) {
	$order->update_meta_value( 'square_payment_id', $payment['payment']['id'] );
	$_POST['square_payment_id'] = $payment['payment']['id'];
	try {
		return $underpaid_submit( $underpaid_square_reply( array( $payment ) ), 'Square payment check' );
	} finally {
		unset( $_POST['square_payment_id'] );
	}
};

$t::test(
	'Square: a payment of the full order total completes the order',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_square_submit, $underpaid_square_payment, $underpaid_fresh ) {
		$underpaid_square_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'square', 110 );
		// 110.00 is 11000 cents.
		$underpaid_square_submit( $order, $underpaid_square_payment( $order, 11000 ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// 3 x 19.99 = 59.97, 7.25% tax = 4.35, total 64.32. The full payment is 6432 cents and must
// complete the order. 6431 cents is a cent short and must not.
$t::test(
	'Square: odd cents: the full amount completes the order, a cent short does not',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_square_submit, $underpaid_square_payment, $underpaid_fresh, $underpaid_finished, $underpaid_next_order ) {
		$underpaid_square_use();
		$t::tax( 7.25 );
		$product = $t::product( 19.99 );
		$t::add( $product, 3 );
		$order = $underpaid_place( 'square', 64.32 );
		$underpaid_square_submit( $order, $underpaid_square_payment( $order, 6432 ) );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), '6432 cents: order is paid' );

		$underpaid_next_order();
		$t::add( $product, 3 );
		$short = $underpaid_place( 'square', 64.32 );
		$underpaid_square_submit( $short, $underpaid_square_payment( $short, 6431 ) );
		$saved = $underpaid_fresh( $short->get_id() );
		$t::same( 'pending', $saved->get_status(), '6431 cents: order still waits for payment' );
		$t::same( false, $underpaid_finished( $saved ), '6431 cents: order not finished' );
	}
);

// Square says the card payment failed (declined), for the full amount.
$t::test(
	'Square: a failed payment leaves the order unpaid and the note says declined',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_square_submit, $underpaid_square_payment, $underpaid_fresh, $underpaid_finished, $underpaid_declined_note ) {
		$underpaid_square_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order                        = $underpaid_place( 'square', 110 );
		$payment                      = $underpaid_square_payment( $order, 11000 );
		$payment['payment']['status'] = 'FAILED';
		$underpaid_square_submit( $order, $payment );
		$errors = implode( ' ', (array) SPC()->cart->get_errors() );
		$t::same( true, false !== strpos( $errors, 'declined' ) && false === strpos( $errors, 'match' ), 'the customer is told it was declined (got: ' . $errors . ')' );
		$saved = $underpaid_fresh( $order->get_id() );
		$t::same( 'pending', $saved->get_status(), 'order still waits for payment' );
		$t::same( false, $underpaid_finished( $saved ), 'order not finished' );
		$underpaid_declined_note( $order->get_id() );
	}
);

$t::test(
	'Square: a payment in another currency leaves the order unpaid',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_square_submit, $underpaid_square_payment, $underpaid_fresh, $underpaid_finished ) {
		$underpaid_square_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'square', 110 );
		// 11000 Canadian cents is not 110 US dollars.
		$underpaid_square_submit( $order, $underpaid_square_payment( $order, 11000, 'CAD' ) );
		$t::same( true, count( (array) SPC()->cart->get_errors() ) > 0, 'checkout shows an error' );
		$saved = $underpaid_fresh( $order->get_id() );
		$t::same( 'pending', $saved->get_status(), 'order still waits for payment' );
		$t::same( false, $underpaid_finished( $saved ), 'order not finished' );
	}
);

// Two orders of the same total. The card step for the second order was never finished, so it
// has no payment on it, and the browser sends the first order's payment ID instead.
$t::test(
	'Square: a payment made for another order leaves this one unpaid',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_submit, $underpaid_square_payment, $underpaid_square_reply, $underpaid_fresh, $underpaid_finished ) {
		$underpaid_square_use();
		$t::tax( 10 );
		$product = $t::product( 100 );
		$t::add( $product );
		$first   = $underpaid_place( 'square', 110 );
		$payment = $underpaid_square_payment( $first, 11000 );

		SPC()->session->set( 'checkout_order_id', '' );
		$second = $underpaid_place( 'square', 110 );
		$t::same( true, $first->get_id() !== $second->get_id(), 'two different orders' );

		$_POST['square_payment_id'] = $payment['payment']['id'];
		try {
			$underpaid_submit( $underpaid_square_reply( array( $payment ) ), 'Square payment check' );
		} finally {
			unset( $_POST['square_payment_id'] );
		}
		$t::same( true, count( (array) SPC()->cart->get_errors() ) > 0, 'checkout shows an error' );
		$saved = $underpaid_fresh( $second->get_id() );
		$t::same( 'pending', $saved->get_status(), 'second order still waits for payment' );
		$t::same( false, $underpaid_finished( $saved ), 'second order not finished' );
	}
);

// $20 of store credit pays part of the order: 100 + 10 tax - 20 = 90 left for the card. The
// check is against the order total, which is what is left after the credit.
$t::test(
	'Square: with store credit, paying what is left completes the order',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_square_submit, $underpaid_square_payment, $underpaid_fresh ) {
		$customer_id = $t::customer();
		update_user_meta( $customer_id, 'sunshine_credits', 20 );
		SPC()->customer = new SPC_Customer( $customer_id );
		SPC()->cart->set_checkout_data_item( 'use_credits', 1 );
		$underpaid_square_use();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'square', 90 );
		$underpaid_square_submit( $order, $underpaid_square_payment( $order, 9000 ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// Square takes yen in whole yen (yen has no smaller unit), so a 2200 yen order is paid with an
// amount of 2200.
$t::test(
	'Square: yen order paid in whole yen completes the order',
	function () use ( $t, $underpaid_square_use, $underpaid_place, $underpaid_square_submit, $underpaid_square_payment, $underpaid_fresh ) {
		$underpaid_square_use();
		$t::option( 'currency', 'JPY' );
		$t::option( 'country', 'JP' );
		$t::tax( 10 );
		$t::add( $t::product( 1000 ), 2 );
		$order = $underpaid_place( 'square', 2200 );
		$underpaid_square_submit( $order, $underpaid_square_payment( $order, 2200, 'JPY' ) );
		$t::same( array(), (array) SPC()->cart->get_errors(), 'no checkout errors' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// A Square order left pending with a payment on it, the way a customer who was charged and then
// closed the browser leaves it.
$underpaid_square_stuck = function ( $price ) use ( $t, $underpaid_place, $underpaid_next_order ) {
	$underpaid_next_order();
	$t::add( $t::product( $price, array( 'taxable' => false ) ) );
	$order = $underpaid_place( 'square', $price );
	$order->update_meta_value( 'square_payment_id', 'sqpay_spc' . $order->get_id() );
	return $order;
};

// Every 15 minutes Sunshine checks pending Square orders from the last 3 days. Here only this
// test's two orders are looked at: one paid in full, one paid 50.00 of 100.00.
$t::test(
	'Square: the 15 minute check finishes the order paid in full and not the one paid short',
	function () use ( $t, $underpaid_square_use, $underpaid_square_stuck, $underpaid_square_payment, $underpaid_square_reply, $underpaid_run, $underpaid_fresh, $underpaid_finished ) {
		$underpaid_square_use();
		$full  = $underpaid_square_stuck( 100 );
		$short = $underpaid_square_stuck( 100 );
		$ids   = array( $full->get_id(), $short->get_id() );
		$only  = function ( $query ) use ( $ids ) {
			if ( 'sunshine-order' === $query->get( 'post_type' ) ) {
				$query->set( 'post__in', $ids );
			}
		};
		$square = sunshine_get_payment_method_by_id( 'square' );
		add_action( 'pre_get_posts', $only );
		try {
			$underpaid_run(
				function () use ( $square ) {
					$square->reconcile_pending_orders();
				},
				$underpaid_square_reply(
					array(
						$underpaid_square_payment( $full, 10000 ),
						$underpaid_square_payment( $short, 5000 ),
					)
				),
				'Square 15 minute check'
			);
		} finally {
			remove_action( 'pre_get_posts', $only );
		}
		$saved_full  = $underpaid_fresh( $full->get_id() );
		$saved_short = $underpaid_fresh( $short->get_id() );
		$t::same( true, $saved_full->is_paid(), 'paid in full: order is paid' );
		$t::same( 'pending', $saved_short->get_status(), 'paid short: order still waits for payment' );
		$t::same( false, $underpaid_finished( $saved_short ), 'paid short: order not finished' );
		$t::same( '1', (string) $saved_short->get_meta_value( 'square_payment_mismatch' ), 'paid short: mismatch noted on the order' );
	}
);

$t::test(
	'Square: the later check does not finish an order with a payment in another currency or for another order',
	function () use ( $t, $underpaid_square_use, $underpaid_square_stuck, $underpaid_square_payment, $underpaid_square_reply, $underpaid_run, $underpaid_fresh, $underpaid_finished ) {
		$underpaid_square_use();
		$euros = $underpaid_square_stuck( 100 );
		$other = $underpaid_square_stuck( 100 );
		$square = sunshine_get_payment_method_by_id( 'square' );
		$results = array();
		$underpaid_run(
			function () use ( $square, $euros, $other, &$results ) {
				$results['euros'] = $square->reconcile_order( $euros, array( 'force' => true ) );
				$results['other'] = $square->reconcile_order( $other, array( 'force' => true ) );
			},
			$underpaid_square_reply(
				array(
					// 10000 euro cents for a 100 dollar order.
					$underpaid_square_payment( $euros, 10000, 'EUR' ),
					// The right amount, but made for the first order.
					$underpaid_square_payment( $other, 10000, 'USD', substr( (string) $euros->get_order_number(), 0, 40 ) ),
				)
			),
			'Square later check'
		);
		foreach ( array(
			'other currency' => $euros,
			'other order'    => $other,
		) as $label => $order ) {
			$saved = $underpaid_fresh( $order->get_id() );
			$t::same( 'pending', $saved->get_status(), $label . ': order still waits for payment' );
			$t::same( false, $underpaid_finished( $saved ), $label . ': order not finished' );
		}
		$t::same( 'mismatch', isset( $results['euros']['action'] ) ? $results['euros']['action'] : null, 'other currency: found as not matching' );
		$t::same( 'mismatch', isset( $results['other']['action'] ) ? $results['other']['action'] : null, 'other order: found as not matching' );
	}
);

// The customer was charged but the page never moved on. Reloading the checkout page finishes
// the order and sends them to the receipt, only when the payment is right.
$t::test(
	'Square: reloading the checkout finishes a paid order, not one paid short',
	function () use ( $t, $underpaid_square_use, $underpaid_square_stuck, $underpaid_square_payment, $underpaid_square_reply, $underpaid_run, $underpaid_fresh, $underpaid_finished ) {
		$underpaid_square_use();
		$square  = sunshine_get_payment_method_by_id( 'square' );
		$on_page = function ( $is_page, $page ) {
			return 'checkout' === $page ? true : $is_page;
		};
		add_filter( 'is_sunshine_page', $on_page, 10, 2 );
		try {
			$full = $underpaid_square_stuck( 100 );
			$run  = $underpaid_run(
				function () use ( $square ) {
					$square->check_order_paid();
				},
				$underpaid_square_reply( array( $underpaid_square_payment( $full, 10000 ) ) ),
				'Square checkout reload'
			);
			$t::same( true, $underpaid_fresh( $full->get_id() )->is_paid(), 'paid in full: order is paid' );
			$t::same( $full->get_received_permalink(), $run['redirect'], 'paid in full: customer sent to the receipt' );

			$short = $underpaid_square_stuck( 100 );
			$run   = $underpaid_run(
				function () use ( $square ) {
					$square->check_order_paid();
				},
				$underpaid_square_reply( array( $underpaid_square_payment( $short, 9999 ) ) ),
				'Square checkout reload'
			);
			$saved = $underpaid_fresh( $short->get_id() );
			$t::same( 'pending', $saved->get_status(), 'a cent short: order still waits for payment' );
			$t::same( false, $underpaid_finished( $saved ), 'a cent short: order not finished' );
			$t::same( null, $run['redirect'], 'a cent short: customer stays on the checkout' );
		} finally {
			remove_filter( 'is_sunshine_page', $on_page, 10 );
		}
	}
);

/*
 * PayPal (Legacy). The customer is sent to PayPal with a form that lists the items, and PayPal
 * tells the site about the payment afterwards with an IPN. Sunshine asks PayPal to confirm the
 * IPN is real ("VERIFIED"), then checks who was paid, the currency and the amount
 * (SPC_Payment_Method_PayPal_Legacy::ipn). Both the form and the IPN end with exit, so they run
 * in a separate process.
 */

$underpaid_legacy_settings = function () use ( $underpaid_settings ) {
	return $underpaid_settings(
		array(
			'currency'                 => 'USD',
			'paypal-legacy_active'     => 1,
			'paypal-legacy_mode'       => 'test',
			'paypal-legacy_email_test' => 'photos@example.com',
			'paypal-legacy_fee'        => 'none',
		)
	);
};

// Send the customer to PayPal: returns the form fields PayPal gets.
$underpaid_legacy_form = function ( $order, $options ) use ( $underpaid_child, $underpaid_form_fields ) {
	$child = $underpaid_child(
		array(
			'method'   => 'paypal-legacy',
			'function' => 'process_payment',
			'order_id' => $order->get_id(),
			'options'  => $options,
			'orders'   => array( $order->get_id() ),
		)
	);
	return $underpaid_form_fields( $child['stdout'] );
};

// What PayPal charges for a cart form: each line's amount x quantity, plus tax, minus discount.
$underpaid_legacy_form_total = function ( $fields ) {
	$total = 0;
	for ( $line = 1; isset( $fields[ 'amount_' . $line ] ); $line++ ) {
		$total += round( (float) $fields[ 'amount_' . $line ], 2 ) * intval( $fields[ 'quantity_' . $line ] );
	}
	$total += isset( $fields['tax_cart'] ) ? (float) $fields['tax_cart'] : 0;
	$total -= isset( $fields['discount_amount_cart'] ) ? (float) $fields['discount_amount_cart'] : 0;
	return round( $total, 2 );
};

// PayPal sends an IPN about a payment, and confirms it as VERIFIED when asked. $ipn holds the
// fields that differ from a payment of $gross dollars to the store for this order.
$underpaid_legacy_ipn = function ( $order, $options, $gross, $ipn = array() ) use ( $underpaid_child ) {
	$fields = array_merge(
		array(
			'txn_type'       => 'cart',
			'payment_status' => 'Completed',
			'mc_gross'       => $gross,
			'mc_currency'    => 'USD',
			'receiver_email' => 'photos@example.com',
			'receiver_id'    => 'SPCRECEIVER',
			'business'       => 'photos@example.com',
			'custom'         => (string) $order->get_id(),
			'txn_id'         => 'SPCTXN' . $order->get_id(),
			'payer_email'    => 'buyer@example.com',
		),
		$ipn
	);
	return $underpaid_child(
		array(
			'method'   => 'paypal-legacy',
			'function' => 'ipn',
			'options'  => $options,
			'get'      => array( 'sunshine_paypal_ipn' => 'paypal_standard_ipn' ),
			'post'     => $fields,
			'raw_body' => http_build_query( $fields ),
			'replies'  => array( array( '#paypal\.com/cgi-bin/webscr#', 200, 'VERIFIED' ) ),
			'orders'   => array( $order->get_id() ),
		)
	);
};

$underpaid_legacy_unpaid = function ( $order_id, $label = '' ) use ( $t, $underpaid_fresh, $underpaid_finished ) {
	$saved = $underpaid_fresh( $order_id );
	$t::same( 'pending', $saved->get_status(), $label . 'order still waits for payment' );
	$t::same( false, $underpaid_finished( $saved ), $label . 'order not finished' );
};

$t::test(
	'PayPal Legacy: a verified payment of the order total to the store completes the order',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_form_total, $underpaid_legacy_ipn, $underpaid_fresh, $underpaid_warnings_from ) {
		$options = $underpaid_legacy_settings();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order  = $underpaid_place( 'paypal-legacy', 110 );
		$fields = $underpaid_legacy_form( $order, $options );
		// 100 + 10 tax = 110.
		$t::money( 110, $underpaid_legacy_form_total( $fields ), 'PayPal is asked for the order total' );
		$t::same( 'photos@example.com', isset( $fields['business'] ) ? $fields['business'] : null, 'paid to the store account' );
		$child = $underpaid_legacy_ipn( $order, $options, '110.00' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
		$t::same( array(), $underpaid_warnings_from( $child, 'paypal-legacy.php' ), 'no PHP warnings from the IPN' );
	}
);

// The PayPal form is built in the customer's browser, so its amounts can be changed there.
// PayPal then charges what the form says, and the IPN is still VERIFIED.
$t::test(
	'PayPal Legacy: a payment smaller than the order leaves it unpaid',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_ipn, $underpaid_legacy_unpaid ) {
		$options = $underpaid_legacy_settings();
		$t::tax( 10 );
		$t::add( $t::product( 100 ) );
		$order = $underpaid_place( 'paypal-legacy', 110 );
		$underpaid_legacy_form( $order, $options );
		$underpaid_legacy_ipn( $order, $options, '1.10' );
		$underpaid_legacy_unpaid( $order->get_id() );
	}
);

$t::test(
	'PayPal Legacy: a payment in another currency or to another PayPal account leaves the order unpaid',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_ipn, $underpaid_legacy_unpaid ) {
		$options = $underpaid_legacy_settings();
		$t::tax( 10 );
		$product = $t::product( 100 );
		$t::add( $product );
		$euros = $underpaid_place( 'paypal-legacy', 110 );
		$underpaid_legacy_form( $euros, $options );
		$underpaid_legacy_ipn( $euros, $options, '110.00', array( 'mc_currency' => 'EUR' ) );
		$underpaid_legacy_unpaid( $euros->get_id(), 'euros: ' );

		// The form's "business" was changed to someone else's account: they got the money.
		SPC()->session->set( 'checkout_order_id', '' );
		$elsewhere = $underpaid_place( 'paypal-legacy', 110 );
		$underpaid_legacy_form( $elsewhere, $options );
		$underpaid_legacy_ipn(
			$elsewhere,
			$options,
			'110.00',
			array(
				'receiver_email' => 'someone-else@example.com',
				'receiver_id'    => 'OTHERRECEIVER',
				'business'       => 'someone-else@example.com',
			)
		);
		$underpaid_legacy_unpaid( $elsewhere->get_id(), 'other account: ' );
	}
);

// The customer was sent to PayPal with one $50 print (55 with tax), came back to the shop,
// added a second print, and the same order was updated to 110. Then they paid the first,
// older PayPal page.
$t::test(
	'PayPal Legacy: paying an older, smaller PayPal page after the cart grew leaves the order unpaid',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_ipn, $underpaid_legacy_unpaid ) {
		$options = $underpaid_legacy_settings();
		$t::tax( 10 );
		$product = $t::product( 50 );
		$t::add( $product );
		$order = $underpaid_place( 'paypal-legacy', 55 );
		$underpaid_legacy_form( $order, $options );
		$t::add( $product );
		$updated = $underpaid_place( 'paypal-legacy', 110 );
		$t::same( $order->get_id(), $updated->get_id(), 'the same order was updated' );
		$underpaid_legacy_ipn( $order, $options, '55.00' );
		$underpaid_legacy_unpaid( $order->get_id() );
	}
);

// A $2 fee for paying with PayPal is part of the order: 100 + 2 = 102. PayPal has to be asked
// for 102. If it charges only 100, the order is $2 short and must stay unpaid.
$t::test(
	'PayPal Legacy: the payment fee is charged, and a payment without it leaves the order unpaid',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_form_total, $underpaid_legacy_ipn, $underpaid_legacy_unpaid ) {
		$options = $underpaid_legacy_settings();
		$options = array_merge( $options, array( 'paypal-legacy_fee' => 'amount', 'paypal-legacy_fee_amount' => '2', 'paypal-legacy_fee_name' => 'PayPal fee' ) );
		foreach ( $options as $key => $value ) {
			$t::option( $key, $value );
		}
		$t::add( $t::product( 100, array( 'taxable' => false ) ) );
		$order  = $underpaid_place( 'paypal-legacy', 102 );
		$fields = $underpaid_legacy_form( $order, $options );
		$t::money( 102, $underpaid_legacy_form_total( $fields ), 'PayPal is asked for the order total, fee included' );
		$underpaid_legacy_ipn( $order, $options, '100.00' );
		$underpaid_legacy_unpaid( $order->get_id() );
	}
);

// A $30 gift card pays part of a $100 order, so 70 is left for PayPal. PayPal must be asked for
// 70, and a verified payment of 70 completes the order.
$t::test(
	'PayPal Legacy: with a gift card, paying what is left completes the order',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_form_total, $underpaid_legacy_ipn, $underpaid_fresh ) {
		$options = $underpaid_legacy_settings();
		$t::add( $t::product( 100, array( 'taxable' => false ) ) );
		$t::gift_card( 30 );
		$order  = $underpaid_place( 'paypal-legacy', 70 );
		$fields = $underpaid_legacy_form( $order, $options );
		$t::money( 70, $underpaid_legacy_form_total( $fields ), 'PayPal is asked for what is left to pay' );
		$underpaid_legacy_ipn( $order, $options, '70.00' );
		$t::same( true, $underpaid_fresh( $order->get_id() )->is_paid(), 'order is paid' );
	}
);

// A yen store: yen has no fractions, and PayPal refuses a yen amount with decimals. Three 1000
// yen prints with 1000 yen off the line (a line discount from an add-on) cost 2000. Each print
// is 666.67 after its share of the discount, so the form must round to whole yen like the rest
// of the store (667 each, then 1 yen off as the discount) and still ask for 2000.
$t::test(
	'PayPal Legacy: a yen order with a line discount sends only whole yen',
	function () use ( $t, $underpaid_legacy_settings, $underpaid_place, $underpaid_legacy_form, $underpaid_legacy_form_total ) {
		$options             = $underpaid_legacy_settings();
		$options['currency'] = 'JPY';
		$t::option( 'currency', 'JPY' );
		$line_discount = function () {
			return 1000;
		};
		add_filter( 'sunshine_cart_item_discount', $line_discount );
		try {
			$t::add( $t::product( 1000, array( 'taxable' => false ) ), 3 );
			$order = $underpaid_place( 'paypal-legacy', 2000 );
		} finally {
			remove_filter( 'sunshine_cart_item_discount', $line_discount );
		}
		$fields = $underpaid_legacy_form( $order, $options );
		$t::same( true, isset( $fields['amount_1'] ), 'the form has an item line' );
		$amounts = array( 'discount_amount_cart' => isset( $fields['discount_amount_cart'] ) ? $fields['discount_amount_cart'] : 0 );
		for ( $line = 1; isset( $fields[ 'amount_' . $line ] ); $line++ ) {
			$amounts[ 'amount_' . $line ] = $fields[ 'amount_' . $line ];
		}
		foreach ( $amounts as $key => $value ) {
			$t::same( true, (float) $value === round( (float) $value ), $key . ' is whole yen (got ' . $value . ')' );
		}
		$t::money( 2000, $underpaid_legacy_form_total( $fields ), 'PayPal is asked for the order total' );
	}
);
