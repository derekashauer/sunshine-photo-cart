<?php
/**
 * Refunds made on Stripe's, PayPal's or Square's own site show on the order, each one once.
 *
 * A refund given in the Stripe dashboard or in PayPal never reached the order (issue #162): it
 * stayed paid in full, reports counted the whole amount, and it could be refunded a second time.
 *
 * Nothing leaves the site: the payment companies' replies are made up here, and the settings used
 * are only changed for this run. A stand-in proves what Sunshine does with a reply, not that the
 * payment company sends it. Test a change to the requests with real test accounts too.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/refunds/run.php
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$passes   = 0;
$failures = 0;
$check    = function ( $what, $expected, $found ) use ( &$passes, &$failures ) {
	if ( $expected === $found ) {
		++$passes;
		WP_CLI::log( "  ok    $what" );
	} else {
		++$failures;
		WP_CLI::log( "  FAIL  $what (expected $expected, found $found)" );
	}
};

foreach ( array(
	'stripe_mode'                => 'test',
	'stripe_secret_key_test'     => 'sk_test_refund_tests',
	'stripe_webhook_secret_test' => 'whsec_refund_tests',
	'paypal_mode'                => 'test',
	'paypal_active'              => '1',
	'paypal_secret_sandbox'      => 'refund-tests',
	'square_mode'                => 'test',
	'square_access_token_test'   => 'refund-tests',
	'currency'                   => 'USD',
) as $key => $value ) {
	add_filter(
		'pre_option_sunshine_' . $key,
		function () use ( $value ) {
			return $value;
		}
	);
}
add_filter(
	'pre_transient_sunshine_paypal_token_test',
	function () {
		return 'refund-tests';
	}
);
add_filter(
	'pre_option_timezone_string',
	function () {
		return 'America/Denver';
	}
);
add_filter( 'pre_wp_mail', '__return_true' );

// What each payment company says. A refund is array( ID, amount, status ).
$stripe_refunds = array();
$stripe_down    = false;
$paypal_refunds = array();
$paypal_down    = false;
// Sign-ups for PayPal's notices, and what PayPal answers to one.
$paypal_webhooks       = array();
$paypal_webhook_answer = array( 'id' => 'WEBHOOK1' );
$square_refunds = array();
$answer         = function ( $body ) {
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $body ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
$made_at = 1766000000; // December 17, 2025, 19:33:20 UTC.
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$stripe_refunds, &$stripe_down, &$paypal_refunds, &$paypal_down, &$paypal_webhook_answer, &$paypal_webhooks, &$square_refunds, $answer, $made_at ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( false !== strpos( $url, 'api.stripe.com' ) ) {
			if ( $stripe_down ) {
				return new WP_Error( 'http_request_failed', 'Stripe is down' );
			}
			if ( 'POST' === $args['method'] ) { // A refund from the order screen.
				parse_str( $args['body'], $sent );
				$stripe_refunds[] = array( 're_screen', (int) $sent['amount'], 'succeeded' );
				return $answer( array( 'id' => 're_screen' ) );
			}
			if ( '/v1/refunds' !== $path ) {
				return $answer( array( 'amount' => 10000 ) );
			}
			$list = array();
			foreach ( array_reverse( $stripe_refunds ) as $refund ) { // Newest first, like Stripe.
				$list[] = array(
					'id'      => $refund[0],
					'amount'  => $refund[1],
					'status'  => $refund[2],
					'created' => $made_at,
				);
			}
			return $answer( array( 'data' => $list ) );
		}
		if ( false !== strpos( $url, 'paypal.com' ) ) {
			if ( $paypal_down ) {
				return new WP_Error( 'http_request_failed', 'PayPal is down' );
			}
			if ( '/v1/notifications/webhooks' === $path ) {
				$paypal_webhooks[] = json_decode( $args['body'], true );
				return $answer( $paypal_webhook_answer );
			}
			$list = array();
			foreach ( $paypal_refunds as $refund ) {
				$list[] = array(
					'id'          => $refund[0],
					'amount'      => array(
						'value'         => $refund[1],
						'currency_code' => 'USD',
					),
					'status'      => $refund[2],
					'create_time' => gmdate( 'Y-m-d\TH:i:s\Z', $made_at ),
				);
			}
			return $answer(
				array(
					'id'             => 'PAYPALORDER',
					'status'         => 'COMPLETED',
					'purchase_units' => array( array( 'payments' => array( 'refunds' => $list ) ) ),
				)
			);
		}
		if ( false !== strpos( $url, 'squareup' ) ) {
			$id = basename( $path );
			if ( isset( $square_refunds[ $id ] ) ) {
				return $answer(
					array(
						'refund' => array(
							'id'           => $id,
							'amount_money' => array(
								'amount'   => $square_refunds[ $id ],
								'currency' => 'USD',
							),
							'status'       => 'COMPLETED',
							'created_at'   => gmdate( 'Y-m-d\TH:i:s\Z', $made_at ),
						),
					)
				);
			}
			return $answer( array( 'payment' => array( 'refund_ids' => array_keys( $square_refunds ) ) ) );
		}
		return new WP_Error( 'blocked', 'Refund tests make no outside requests' );
	},
	10,
	3
);

$home          = home_url();
$paypal_client = 'refund-tests';
add_filter(
	'pre_option_home',
	function () use ( &$home ) {
		return $home;
	}
);
add_filter(
	'pre_option_sunshine_paypal_client_id_sandbox',
	function () use ( &$paypal_client ) {
		return $paypal_client;
	}
);
$paypal_signed_up = get_option( 'sunshine_paypal_webhook_test' );
delete_option( 'sunshine_paypal_webhook_test' );
delete_transient( 'sunshine_paypal_webhook_tried' );

$orders = array();
$order  = function ( $method, $meta = array(), $status = 'new' ) use ( &$orders ) {
	$id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-order',
			'post_title'  => 'Refund test order',
			'post_status' => 'publish',
			'meta_input'  => $meta + array(
				'payment_method'           => $method,
				'mode'                     => 'test',
				'total'                    => 100,
				'currency'                 => 'USD',
				'email'                    => 'refund-test@example.com',
				'stripe_payment_intent_id' => 'pi_refund_test_' . count( $orders ),
				'paypal_order_id'          => 'PAYPALORDER',
				'square_payment_id'        => 'SQUAREPAYMENT',
			),
		)
	);
	wp_set_object_terms( $id, $status, 'sunshine-order-status' );
	$orders[] = $id;
	return $id;
};

// The order as saved: its refunds, and its status.
$saved = function ( $id ) {
	clean_post_cache( $id );
	$order   = new SPC_Order( $id );
	$amounts = array();
	foreach ( (array) ( $order->get_refunds() ? $order->get_refunds() : array() ) as $refund ) {
		$amounts[] = $refund['amount'];
	}
	return ( $amounts ? implode( ' + ', $amounts ) : 'none' ) . ', ' . $order->get_status();
};

// Send Stripe's notice about a refund the way Stripe does. Returns the HTTP status Stripe gets.
class SPC_Refund_Test_Input { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	public static $body = '';
	public $context;
	private $position = 0;
	public function stream_open( $path ) {
		return 'php://input' === $path;
	}
	public function stream_read( $count ) {
		$chunk           = substr( self::$body, $this->position, $count );
		$this->position += strlen( $chunk );
		return $chunk;
	}
	public function stream_eof() {
		return $this->position >= strlen( self::$body );
	}
	public function stream_stat() {
		return array();
	}
}
// Hand a notice to a payment method the way WordPress does. Returns the HTTP status it answers.
$deliver = function ( $method, $body ) {
	SPC_Refund_Test_Input::$body                = $body;
	$_GET[ 'sunshine_' . $method . '_webhook' ] = 1;
	// The handler ends with exit, right after it sets the status.
	$stop = function ( $header, $code ) {
		throw new RuntimeException( (string) $code );
	};
	add_filter( 'status_header', $stop, 10, 2 );
	stream_wrapper_unregister( 'php' );
	stream_wrapper_register( 'php', 'SPC_Refund_Test_Input' );
	$code = 'no answer';
	try {
		sunshine_get_payment_method_by_id( $method )->process_webhook();
	} catch ( RuntimeException $e ) {
		$code = $e->getMessage();
	}
	stream_wrapper_restore( 'php' );
	remove_filter( 'status_header', $stop, 10 );
	unset( $_GET[ 'sunshine_' . $method . '_webhook' ] );
	return $code;
};
$notice  = function ( $payment_intent, $secret = 'whsec_refund_tests', $event = null ) use ( $deliver ) {
	$body = wp_json_encode(
		$event ? $event : array(
			'type' => 'charge.refunded',
			'data' => array(
				'object' => array(
					'id'             => 'ch_test',
					'payment_intent' => $payment_intent,
				),
			),
		)
	);
	$_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=1,v1=' . hash_hmac( 'sha256', '1.' . $body, $secret );

	$code = $deliver( 'stripe', $body );
	unset( $_SERVER['HTTP_STRIPE_SIGNATURE'] );
	return $code;
};
// PayPal's notice, trimmed from a real one. "up" is the payment the refund was given on.
$paypal_notice = function ( $capture_id, $refund_id = 'PP1', $type = 'PAYMENT.CAPTURE.REFUNDED' ) use ( $deliver ) {
	return $deliver(
		'paypal',
		wp_json_encode(
			array(
				'event_type' => $type,
				'resource'   => array(
					'id'     => $refund_id,
					'amount' => array(
						'value'         => '999.00',
						'currency_code' => 'USD',
					),
					'links'  => array(
						array(
							'href' => 'https://api.sandbox.paypal.com/v2/payments/refunds/' . $refund_id,
							'rel'  => 'self',
						),
						array(
							'href' => 'https://api.sandbox.paypal.com/v2/payments/captures/' . $capture_id,
							'rel'  => 'up',
						),
					),
				),
			)
		)
	);
};

// Open the order on its screen in wp-admin, before anything is shown.
if ( ! class_exists( 'SPC_Admin_Order' ) ) {
	include_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/sunshine-order.php';
}
$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
wp_set_current_user( $admins[0]->ID );
$open = function ( $id ) {
	$_GET = array(
		'post'   => $id,
		'action' => 'edit',
	);
	do_action( 'load-post.php' ); // phpcs:ignore WordPress.NamingConventions
	$_GET = array();
};

try {
	WP_CLI::log( 'Stripe tells the site' );
	$id             = $order( 'stripe' );
	$pi             = get_post_meta( $id, 'stripe_payment_intent_id', true );
	$stripe_refunds = array( array( 're_1', 2550, 'succeeded' ), array( 're_bad', 900, 'failed' ) );
	$check( 'a notice signed with another secret is refused', '400', $notice( $pi, 'whsec_somebody_else' ) );
	$check( 'and records nothing', 'none, new', $saved( $id ) );
	$stripe_down = true;
	$check( 'when Stripe cannot be asked, Stripe is told to send the notice again', '503', $notice( $pi ) );
	$check( 'and nothing is recorded', 'none, new', $saved( $id ) );
	$stripe_down = false;
	$check( 'a notice about a part refund is taken', '200', $notice( $pi ) );
	$check( 'the part refund is on the order, the failed one is not, and the status stays', '25.5, new', $saved( $id ) );
	$rows = get_post_meta( $id, 'refunds', true );
	$check( 'it has the day it was made at Stripe', '2025-12-17 12:33', $rows ? gmdate( 'Y-m-d H:i', $rows[0]['date'] ) : 'no refund' );
	$notice( $pi );
	$check( 'the same notice again changes nothing', '25.5, new', $saved( $id ) );
	$stripe_refunds[] = array( 're_2', 2550, 'succeeded' );
	$notice( $pi );
	$check( 'a second refund of the same amount is recorded too', '25.5 + 25.5, new', $saved( $id ) );
	$stripe_refunds[] = array( 're_3', 4900, 'pending' );
	$notice( $pi );
	$check( 'a refund Stripe has not finished waits, it can still fail', '25.5 + 25.5, new', $saved( $id ) );
	$stripe_refunds[3][2] = 'succeeded';
	$notice( $pi );
	$check( 'refunding the rest makes the order Refunded', '25.5 + 25.5 + 49, refunded', $saved( $id ) );
	$check( 'a refund of a payment that is not an order here is taken and ignored', '200', $notice( 'pi_from_other_software' ) );

	WP_CLI::log( 'Two orders holding the same Stripe payment' );
	$paid           = $order( 'stripe', array( 'stripe_payment_intent_id' => 'pi_shared' ) );
	$refused        = $order( 'stripe', array( 'stripe_payment_intent_id' => 'pi_shared' ), 'pending' );
	$stripe_refunds = array();
	sunshine_get_payment_method_by_id( 'stripe' )->process_refund( $refused );
	$check( 'the unpaid one cannot send back the money of the paid one', 0, count( $stripe_refunds ) );
	$stripe_refunds = array( array( 're_shared', 10000, 'succeeded' ) );
	$open( $refused );
	$check( 'opening the unpaid one leaves it Pending', 'none, pending', $saved( $refused ) );
	$notice( 'pi_shared' );
	$check( 'the refund goes on the paid one', '100, refunded', $saved( $paid ) );
	$check( 'and not on the unpaid one', 'none, pending', $saved( $refused ) );

	WP_CLI::log( 'A second Stripe payment for an order that is finished' );
	$id = $order(
		'stripe',
		array(
			'stripe_payment_intent_id' => 'pi_kept',
			'post_processed'           => 1,
		)
	);
	$notice(
		'',
		'whsec_refund_tests',
		array(
			'type' => 'payment_intent.succeeded',
			'data' => array(
				'object' => array(
					'id'       => 'pi_extra',
					'metadata' => array( 'order_id' => (string) $id ),
				),
			),
		)
	);
	$check( 'the order keeps the payment it was finished with', 'pi_kept', get_post_meta( $id, 'stripe_payment_intent_id', true ) );

	WP_CLI::log( 'A refund from the order screen' );
	$id                            = $order( 'stripe' );
	$stripe_refunds                = array();
	$_POST['stripe_refund_amount'] = '40';
	sunshine_get_payment_method_by_id( 'stripe' )->process_refund( $id );
	$_POST = array();
	$notice( get_post_meta( $id, 'stripe_payment_intent_id', true ) );
	$check( 'is not counted again when Stripe tells the site about it', '40, new', $saved( $id ) );

	WP_CLI::log( 'Opening the order' );
	$paypal_refunds = array( array( 'PP1', '30.00', 'COMPLETED' ), array( 'PP2', '5.00', 'CANCELLED' ) );
	$id             = $order( 'paypal' );
	$open( $id );
	$check( 'shows a part refund made in PayPal, not a cancelled one', '30, new', $saved( $id ) );
	$open( $id );
	$check( 'a second time changes nothing', '30, new', $saved( $id ) );
	$paypal_refunds[] = array( 'PP3', '70.00', 'COMPLETED' );
	$open( $id );
	$check( 'shows the rest refunded in PayPal', '30 + 70, refunded', $saved( $id ) );

	$square_refunds = array( 'SQ1' => 1234 );
	$id             = $order( 'square' );
	$open( $id );
	$check( 'shows a part refund made in Square', '12.34, new', $saved( $id ) );
	$yen = function () {
		return 'JPY';
	};
	add_filter( 'pre_option_sunshine_currency', $yen, 20 );
	$id = $order( 'square' );
	$open( $id );
	remove_filter( 'pre_option_sunshine_currency', $yen, 20 );
	$check( 'in the money it was paid in, also when the store has changed to yen', '12.34, new', $saved( $id ) );

	$stripe_refunds = array( array( 're_jp', 700, 'succeeded' ) );
	$id             = $order(
		'stripe',
		array(
			'currency' => 'JPY',
			'total'    => 1000,
		)
	);
	$open( $id );
	$check( 'shows a Stripe refund in yen as yen', '700, new', $saved( $id ) );

	WP_CLI::log( 'Refunds already on the order' );
	$row            = function ( $amount ) {
		return array(
			'date'   => 1,
			'amount' => $amount,
			'reason' => '',
		);
	};
	$paypal_refunds = array( array( 'PP1', '30.00', 'COMPLETED' ), array( 'PP2', '10.00', 'COMPLETED' ) );
	$id             = $order( 'paypal', array( 'refunds' => array( $row( 30 ) ) ) );
	$open( $id );
	$check( 'one saved before this version is not added again, the missing one is', '30 + 10, new', $saved( $id ) );
	$paypal_refunds = array( array( 'PP1', '20.00', 'COMPLETED' ), array( 'PP2', '30.00', 'COMPLETED' ) );
	$id             = $order( 'paypal', array( 'refunds' => array( $row( 50 ) ) ) );
	$open( $id );
	$check( 'two refunds recorded as one are not added again', '50, new', $saved( $id ) );
	$paypal_refunds[] = array( 'PP3', '5.00', 'COMPLETED' );
	$open( $id );
	$check( 'and the next refund still is', '50 + 5, new', $saved( $id ) );
	$paypal_refunds = array( array( 'PP1', '150.00', 'COMPLETED' ) );
	$id             = $order( 'paypal' );
	$open( $id );
	$check( 'never more is refunded than the order total', '100, refunded', $saved( $id ) );

	$id = $order( 'paypal', array(), 'pending' );
	$open( $id );
	$check( 'a payment refunded while its order was held as Pending shows too', '100, refunded', $saved( $id ) );

	WP_CLI::log( 'A refund notice from PayPal' );
	$paypal_refunds = array( array( 'PP1', '30.00', 'COMPLETED' ) );
	$id             = $order( 'paypal', array( 'paypal_capture_id' => 'CAPTURE1' ) );
	$paypal_down    = true;
	$check( 'when PayPal cannot be asked, PayPal is told to send the notice again', '503', $paypal_notice( 'CAPTURE1' ) );
	$paypal_down = false;
	$check( 'and nothing is recorded from the notice alone', 'none, new', $saved( $id ) );
	$check( 'a notice about another kind of event is taken and ignored', '200, none, new', $paypal_notice( 'CAPTURE1', 'PP1', 'PAYMENT.CAPTURE.COMPLETED' ) . ', ' . $saved( $id ) );
	$check( 'a notice about a part refund is taken', '200', $paypal_notice( 'CAPTURE1' ) );
	$check( 'the refund shows, with the amount PayPal gives when asked and not the one in the notice', '30, new', $saved( $id ) );
	$paypal_notice( 'CAPTURE1' );
	$check( 'the same notice again changes nothing', '30, new', $saved( $id ) );
	$check( 'a refund PayPal does not list yet is asked for again', '503, 30, new', $paypal_notice( 'CAPTURE1', 'PP2' ) . ', ' . $saved( $id ) );
	$paypal_refunds[1] = array( 'PP2', '70.00', 'PENDING' );
	$check( 'so is one PayPal has not finished', '503, 30, new', $paypal_notice( 'CAPTURE1', 'PP2' ) . ', ' . $saved( $id ) );
	$paypal_refunds[1] = array( 'PP2', '70.00', 'COMPLETED' );
	$paypal_notice( 'CAPTURE1', 'PP2' );
	$check( 'a notice about the rest makes the order Refunded', '30 + 70, refunded', $saved( $id ) );
	$check( 'a refund of a payment that is not an order here is taken and ignored', '200', $paypal_notice( 'FROM_OTHER_SOFTWARE' ) );
	$check( 'a notice about a refund recorded by hand on a refunded order is taken', '200', $paypal_notice( 'CAPTURE1', 'PP3' ) );
	$id = $order( 'paypal', array( 'paypal_capture_id' => '' ) );
	$deliver( 'paypal', '{"event_type":"PAYMENT.CAPTURE.REFUNDED","resource":{"id":"PP1","links":[]}}' );
	$check( 'a notice without a payment does not match an order that has none', 'none, new', $saved( $id ) );
	$id = $order(
		'paypal',
		array(
			'paypal_capture_id' => 'CAPTURELIVE',
			'mode'              => 'live',
		)
	);
	$check( 'a live refund while the store is in Sandbox mode is asked for again', '503, none, new', $paypal_notice( 'CAPTURELIVE' ) . ', ' . $saved( $id ) );
	foreach ( array( '', 'not json', '[]', '{"event_type":"PAYMENT.CAPTURE.REFUNDED","resource":{"links":["x",{"rel":"up","href":["y"]}]}}' ) as $junk ) {
		$check( 'junk is taken and ignored: ' . $junk, '200', $deliver( 'paypal', $junk ) );
	}

	WP_CLI::log( 'Signing up for notices from PayPal' );
	$paypal = sunshine_get_payment_method_by_id( 'paypal' );
	$home   = 'https://photos.example.com';
	$sign_up = function () use ( $paypal, &$paypal_webhooks ) {
		$paypal_webhooks = array();
		wp_clear_scheduled_hook( 'sunshine_paypal_setup_webhook' );
		$paypal->schedule_webhook_setup();
		if ( wp_next_scheduled( 'sunshine_paypal_setup_webhook' ) ) {
			wp_clear_scheduled_hook( 'sunshine_paypal_setup_webhook' );
			$paypal->setup_webhook();
		}
		return count( $paypal_webhooks );
	};
	$check( 'a new site signs up', 1, $sign_up() );
	$check( 'for refunds, at its own address', 'https://photos.example.com/?sunshine_paypal_webhook=1 PAYMENT.CAPTURE.REFUNDED', $paypal_webhooks[0]['url'] . ' ' . implode( ',', wp_list_pluck( $paypal_webhooks[0]['event_types'], 'name' ) ) );
	$check( 'only once', 0, $sign_up() );
	$paypal_client = 'another-app';
	$check( 'again with a new PayPal app', 1, $sign_up() );
	$home                  = 'https://moved.example.com';
	$paypal_webhook_answer = array( 'name' => 'VALIDATION_ERROR' );
	$check( 'and again after the site moved', 1, $sign_up() );
	$check( 'when PayPal says no, it is not asked again right away', 0, $sign_up() );
	delete_transient( 'sunshine_paypal_webhook_tried' );
	$paypal_webhook_answer = array( 'name' => 'WEBHOOK_URL_ALREADY_EXISTS' );
	$check( 'but a day later it is', 1, $sign_up() );
	delete_transient( 'sunshine_paypal_webhook_tried' );
	$check( 'an address PayPal already has counts as signed up', 0, $sign_up() );
	$home = 'http://photos.example.com';
	$check( 'a site without https does not try, PayPal would refuse it', 0, $sign_up() );
	$home          = 'https://third.example.com';
	$paypal_client = '';
	$check( 'nor does one without PayPal keys', 0, $sign_up() );

	WP_CLI::log( 'Orders left alone' );
	$id = $order( 'paypal', array( 'mode' => 'live' ) );
	$open( $id );
	$check( 'an order paid in the live account while the store is in test mode', 'none, new', $saved( $id ) );
} finally {
	foreach ( $orders as $id ) {
		wp_delete_post( $id, true );
	}
	// Only "signed up" is put back. A site that was not signs up on its next admin visit.
	delete_option( 'sunshine_paypal_webhook_test' );
	delete_transient( 'sunshine_paypal_webhook_tried' );
	if ( $paypal_signed_up ) {
		update_option( 'sunshine_paypal_webhook_test', $paypal_signed_up, false );
	}
}

WP_CLI::log( "$passes passed, $failures failed" );
if ( $failures ) {
	WP_CLI::halt( 1 );
}
