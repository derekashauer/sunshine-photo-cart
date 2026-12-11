<?php
/**
 * Store credit and discount codes used by several orders at the same moment.
 *
 * Credit on an account pays for one order, and a code with one use left goes to one order. An order
 * a customer has already paid for is always finished, and says what really came off the account.
 *
 * Every order is finished by its own process. All of them load first and then start together.
 *
 * Run on a test site with the Discounts add-on, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/at-once/orders.php
 *
 * Deletes what it makes at the end.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}
if ( ! function_exists( 'sunshine_get_discount_by_code' ) ) {
	WP_CLI::error( 'Turn on the Discounts add-on first.' );
}

add_filter( 'sunshine_checkout_allow_order_notify', '__return_false' );

// One of the processes: load an order, wait for the signal, finish it.
if ( isset( $args[1] ) ) {
	list( $how, $order_id ) = $args;
	$one_order              = sunshine_get_order( (int) $order_id );
	if ( $one_order->get_customer() ) {
		$one_order->get_customer()->get_credits();
	}
	array_map( 'sunshine_get_discount_by_code', (array) $one_order->get_discounts() );
	echo "ready\n";
	fgets( STDIN );
	if ( 'paid' === $how ) {
		// A payment service says the customer has paid.
		SPC()->cart->post_process_order( $one_order );
		echo 'finished';
	} else {
		SPC()->session->set( 'checkout_order_id', (int) $order_id );
		SPC()->cart->set_checkout_data_item( 'payment_method', $how );
		echo SPC()->cart->process_order() ? 'finished' : 'refused';
	}
	return;
}

// This run's own checkout session isn't saved.
remove_action( 'shutdown', array( SPC()->session, 'write_data' ), 0 );

$GLOBALS['spc_orders_t'] = array(
	'passes'   => 0,
	'failures' => 0,
	'posts'    => array(),
	'users'    => array(),
);

/**
 * Record one check and print it.
 *
 * @param string $what     What is checked.
 * @param mixed  $expected What it should be.
 * @param mixed  $found    What it is.
 */
function spc_orders_same( $what, $expected, $found ) {
	if ( $expected === $found ) {
		++$GLOBALS['spc_orders_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_orders_t']['failures'];
		WP_CLI::log( "  FAIL  $what (expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $found ) . ')' );
	}
}

/**
 * Make a customer with store credit.
 *
 * @param float $credits Credit on the account.
 * @return int User ID.
 */
function spc_orders_customer( $credits ) {
	$name    = 'spc_orders_' . wp_generate_password( 8, false );
	$user_id = wp_insert_user(
		array(
			'user_login' => $name,
			'user_email' => $name . '@example.com',
			'user_pass'  => wp_generate_password(),
			'role'       => 'sunshine_customer',
		)
	);

	$GLOBALS['spc_orders_t']['users'][] = $user_id;
	( new SPC_Customer( $user_id ) )->set_credits( $credits );
	return $user_id;
}

/**
 * Make a discount code.
 *
 * @param array $limits Its limits.
 * @return int Discount ID.
 */
function spc_orders_code( $limits ) {
	$discount_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-discount',
			'post_title'  => 'SPC Orders',
			'post_status' => 'publish',
			'meta_input'  => $limits + array(
				'code'            => 'SPCORDERS' . strtoupper( wp_generate_password( 8, false ) ),
				'discount_type'   => 'percent-total',
				'discount_amount' => 100,
			),
		)
	);

	$GLOBALS['spc_orders_t']['posts'][] = $discount_id;
	return $discount_id;
}

/**
 * Save an order the way checkout does, ready for its last step.
 *
 * @param array $order_data User, email, credits, code, total and payment method.
 * @return int Order ID.
 */
function spc_orders_order( $order_data ) {
	$order = new SPC_Order();
	$order->set_cart(
		array(
			array(
				'product_id'  => $GLOBALS['spc_orders_t']['posts'][0],
				'image_id'    => 0,
				'gallery_id'  => 0,
				'price_level' => (int) sunshine_get_default_price_level_id(),
				'qty'         => 1,
				'price'       => 100,
				'hash'        => wp_generate_password( 10, false ),
				'type'        => 'print',
				'meta'        => array(),
			),
		)
	);
	$order->set_total( isset( $order_data['total'] ) ? $order_data['total'] : 0 );
	if ( isset( $order_data['user'] ) ) {
		$order->update_meta_value( 'customer_id', $order_data['user'] );
	}
	$order->update_meta_value( 'email', isset( $order_data['email'] ) ? $order_data['email'] : 'guest' . wp_rand() . '@example.com' );
	$order->update_meta_value( 'payment_method', isset( $order_data['method'] ) ? $order_data['method'] : 'free' );
	if ( isset( $order_data['credits'] ) ) {
		$order->set_credits( $order_data['credits'] );
	}
	if ( isset( $order_data['code'] ) ) {
		$order->set_discounts( array( get_post_meta( $order_data['code'], 'code', true ) ) );
	}
	$order->save();

	$GLOBALS['spc_orders_t']['posts'][] = $order->get_id();
	return $order->get_id();
}

/**
 * Save four of the same order.
 *
 * @param array $order_data See spc_orders_order().
 * @return int[] Order IDs.
 */
function spc_orders_four( $order_data ) {
	return array_map( 'spc_orders_order', array_fill( 0, 4, $order_data ) );
}

/**
 * Finish orders at the same moment, each in its own process.
 *
 * @param int[]  $order_ids Orders.
 * @param string $how       Payment method checkout has, or "paid" for a payment service's notice.
 * @return int[] How many were finished and how many were refused.
 */
function spc_orders_finish( $order_ids, $how = 'free' ) {
	$running = array();
	foreach ( $order_ids as $order_id ) {
		$command = WP_CLI\Utils\esc_cmd( '%s %s --path=%s eval-file %s %s %s', WP_CLI\Utils\get_php_binary(), $GLOBALS['argv'][0], ABSPATH, __FILE__, $how, $order_id );
		$pipes   = array();
		$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
			$command,
			array(
				array( 'pipe', 'r' ),
				array( 'pipe', 'w' ),
				array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);

		$running[] = array( $process, $pipes );
	}
	foreach ( $running as list( , $pipes ) ) {
		do {
			$line = fgets( $pipes[1] );
		} while ( false !== $line && "ready\n" !== $line );
	}
	foreach ( $running as list( , $pipes ) ) {
		fwrite( $pipes[0], "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}
	$answers = array();
	foreach ( $running as list( $process, $pipes ) ) {
		$answers[] = trim( stream_get_contents( $pipes[1] ) );
		proc_close( $process );
	}
	wp_cache_flush(); // The other processes changed what this one has loaded.
	return array( count( array_keys( $answers, 'finished', true ) ), count( array_keys( $answers, 'refused', true ) ) );
}

/**
 * Credit left on an account.
 *
 * @param int $user_id User ID.
 * @return float
 */
function spc_orders_credits_left( $user_id ) {
	return (float) ( new SPC_Customer( $user_id ) )->get_credits();
}

$GLOBALS['spc_orders_t']['posts'][] = wp_insert_post(
	array(
		'post_type'   => 'sunshine-product',
		'post_title'  => 'SPC Orders',
		'post_status' => 'publish',
		'meta_input'  => array( 'type' => 'print' ),
	)
);

WP_CLI::log( 'Store credit' );
$user = spc_orders_customer( 100 );
$four = spc_orders_four(
	array(
		'user'    => $user,
		'credits' => 100,
	)
);
spc_orders_same( '$100 pays for one of four $100 orders', array( 1, 3 ), spc_orders_finish( $four ) );
spc_orders_same( 'and is gone', 0.0, spc_orders_credits_left( $user ) );

$user = spc_orders_customer( 450 );
$four = spc_orders_four(
	array(
		'user'    => $user,
		'credits' => 100,
	)
);
spc_orders_same( '$450 pays for all four', array( 4, 0 ), spc_orders_finish( $four ) );
spc_orders_same( 'and $50 is left', 50.0, spc_orders_credits_left( $user ) );

WP_CLI::log( 'Discount codes' );
$code = spc_orders_code( array( 'max_uses' => 1 ) );
$four = spc_orders_four( array( 'code' => $code ) );
spc_orders_same( 'the last use of a code goes to one of four customers', array( 1, 3 ), spc_orders_finish( $four ) );
spc_orders_same( 'and is counted once', 1, (int) get_post_meta( $code, 'use_count', true ) );

$code = spc_orders_code( array( 'max_uses_per_person' => 1 ) );
$four = spc_orders_four(
	array(
		'code'  => $code,
		'email' => 'spc-orders@example.com',
	)
);
spc_orders_same( 'a code for one order per person goes to one of their four', array( 1, 3 ), spc_orders_finish( $four ) );
$four = spc_orders_four( array( 'code' => $code ) );
spc_orders_same( 'and to four other people', array( 4, 0 ), spc_orders_finish( $four ) );
spc_orders_same( 'and every use is counted', 5, (int) get_post_meta( $code, 'use_count', true ) );

WP_CLI::log( 'One order sent twice (a double click)' );
$user  = spc_orders_customer( 250 );
$code  = spc_orders_code( array( 'max_uses' => 1 ) );
$twice = spc_orders_order(
	array(
		'user'    => $user,
		'credits' => 100,
		'code'    => $code,
	)
);
spc_orders_same( 'both are told it went through', array( 2, 0 ), spc_orders_finish( array( $twice, $twice ) ) );
spc_orders_same( 'and it used $100 and the code once', array( 150.0, 1 ), array( spc_orders_credits_left( $user ), (int) get_post_meta( $code, 'use_count', true ) ) );

WP_CLI::log( 'Orders a payment service has taken the rest of the money for' );
$user = spc_orders_customer( 100 );
$code = spc_orders_code( array( 'max_uses' => 1 ) );
$four = spc_orders_four(
	array(
		'user'    => $user,
		'credits' => 100,
		'code'    => $code,
		'total'   => 40,
		'method'  => 'stripe',
	)
);
spc_orders_same( 'none is refused', array( 4, 0 ), spc_orders_finish( $four, 'paid' ) );
$on_orders = array();
foreach ( $four as $order_id ) {
	$on_orders[] = (float) sunshine_get_order( $order_id )->get_credits();
}
rsort( $on_orders );
spc_orders_same( 'one used the $100, the others say they used none', array( 100.0, 0.0, 0.0, 0.0 ), $on_orders );
spc_orders_same( 'nothing is left on the account', 0.0, spc_orders_credits_left( $user ) );
spc_orders_same( 'and every use of the code is counted', 4, (int) get_post_meta( $code, 'use_count', true ) );
$noted = 0;
foreach ( $four as $order_id ) {
	foreach ( (array) sunshine_get_order( $order_id )->get_log() as $entry ) {
		if ( false !== strpos( $entry->comment_content, 'had no uses left when this order was paid' ) ) {
			++$noted;
		}
	}
}
spc_orders_same( 'the three past the limit say so on the order', 3, $noted );

WP_CLI::log( 'The store credit and the code went to another order while this customer was at checkout' );
add_filter(
	'sunshine_allowed_payment_methods',
	function ( $methods ) {
		return $methods + array_fill_keys( array( 'paypal', 'stripe', 'square', 'mercadopago' ), true );
	},
	PHP_INT_MAX
);
$stripe_form = '';
add_filter(
	'pre_option_sunshine_stripe_checkout_mode',
	function () use ( &$stripe_form ) {
		return $stripe_form;
	}
);
$answers = function ( $order_data ) use ( &$stripe_form ) {
	$answers = array();
	foreach ( array( 'paypal', 'stripe hosted', 'stripe embedded', 'square', 'mercadopago' ) as $way ) {
		list( $method, $stripe_form ) = explode( ' ', $way . ' ' );

		// A stand-in for the payment service, which says the payment is fine.
		$payment_step = 'sunshine_checkout_process_payment_' . $method;
		remove_all_actions( $payment_step );
		add_action( $payment_step, '__return_null' );
		$before = did_action( $payment_step );

		SPC()->cart = new SPC_Cart();
		SPC()->session->set( 'checkout_order_id', spc_orders_order( array( 'method' => $method ) + $order_data ) );
		SPC()->cart->set_checkout_data_item( 'payment_method', $method );
		SPC()->cart->process_order();
		$answers[ $way ] = did_action( $payment_step ) > $before ? 'goes on' : 'stopped';
	}
	return $answers;
};
// PayPal and Stripe's own page have not charged yet, so the order is stopped. Stripe's form on the
// page, Square and Mercado Pago have, so it goes on.
$expected = array(
	'paypal'          => 'stopped',
	'stripe hosted'   => 'stopped',
	'stripe embedded' => 'goes on',
	'square'          => 'goes on',
	'mercadopago'     => 'goes on',
);

$code = spc_orders_code( array( 'max_uses' => 1 ) );
update_post_meta( $code, 'use_count', 1 );
$used_up = array(
	'user'    => spc_orders_customer( 0 ),
	'credits' => 100,
	'code'    => $code,
	'total'   => 40,
);
spc_orders_same( 'only a customer who has not paid yet is stopped', $expected, $answers( $used_up ) );

WP_CLI::log( 'An item sold out while this customer was at checkout' );
add_action(
	'sunshine_checkout_before_payment',
	function () {
		SPC()->cart->add_error( 'Sold out' );
	}
);
spc_orders_same( 'only a customer who has not paid yet is stopped', $expected, $answers( array( 'total' => 40 ) ) );

foreach ( $GLOBALS['spc_orders_t']['posts'] as $made ) {
	wp_delete_post( $made, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
array_map( 'wp_delete_user', $GLOBALS['spc_orders_t']['users'] );

$t = $GLOBALS['spc_orders_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
