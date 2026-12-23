<?php
/**
 * Who can open an invoice, over real page requests.
 *
 * The View invoice link in an email is made by whoever sets the email off: the photographer, a payment
 * notice, the customer's own checkout. It has to open for the customer whoever made it (issue #186), and
 * for nobody who only knows or guesses an order number.
 *
 * Makes its own customers and orders, and deletes them. Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/orders/invoice-links.php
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

// What a visitor gets at $url: 'invoice', 'the order', 'account page' (it has the login form) or 'something else'.
$location = '';
$open     = function ( $url, $user_id = 0 ) use ( &$location ) {
	$cookies = array();
	if ( $user_id ) {
		$expires   = time() + HOUR_IN_SECONDS;
		$cookies[] = new WP_Http_Cookie(
			array(
				'name'  => LOGGED_IN_COOKIE,
				'value' => wp_generate_auth_cookie( $user_id, $expires, 'logged_in', WP_Session_Tokens::get_instance( $user_id )->create( $expires ) ),
			)
		);
	}
	$response = wp_remote_get(
		html_entity_decode( $url ),
		array(
			'cookies'     => $cookies,
			'redirection' => 0,
			'sslverify'   => false,
			'timeout'     => 60,
		)
	);
	if ( is_wp_error( $response ) ) {
		throw new RuntimeException( $response->get_error_message() );
	}
	$location = (string) wp_remote_retrieve_header( $response, 'location' );
	if ( false !== strpos( wp_remote_retrieve_body( $response ), 'id="sunshine--invoice"' ) ) {
		return false !== strpos( (string) wp_remote_retrieve_header( $response, 'cache-control' ), 'no-store' ) ? 'invoice' : 'an invoice that can be cached';
	}
	if ( false !== strpos( wp_remote_retrieve_body( $response ), 'sunshine--order' ) ) {
		return 'the order';
	}
	return untrailingslashit( sunshine_get_page_url( 'account' ) ) === untrailingslashit( strtok( $location, '?' ) ) ? 'account page' : 'something else';
};

$users = array();
foreach ( array( 'customer', 'stranger' ) as $name ) {
	$users[ $name ] = wp_insert_user(
		array(
			'user_login' => 'invoice-test-' . $name . '-' . wp_rand(),
			'user_email' => 'invoice-test-' . $name . '-' . wp_rand() . '@example.com',
			'user_pass'  => wp_generate_password(),
			'role'       => 'sunshine_customer',
		)
	);
}
$orders = array();
foreach ( array(
	'account' => array( $users['customer'], 'spc_order_accountkey123' ),
	'guest'   => array( '', 'spc_order_guestkey12345' ),
	'other'   => array( $users['stranger'], 'spc_order_otherkey12345' ),
	'keyless' => array( $users['customer'], '' ),
) as $name => $who ) {
	$id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-order',
			'post_title'  => 'Invoice test order',
			'post_status' => 'publish',
			'meta_input'  => array(
				'customer_id' => $who[0],
				'order_key'   => $who[1],
				'total'       => 10,
				'email'       => 'invoice-test@example.com',
			),
		)
	);
	wp_set_object_terms( $id, 'new', 'sunshine-order-status' );
	$orders[ $name ] = $id;
}
$link = function ( $name, $made_by ) use ( $orders ) {
	wp_set_current_user( $made_by );
	$url = sunshine_get_order( $orders[ $name ] )->get_invoice_permalink();
	wp_set_current_user( 0 );
	return $url;
};
$page = function ( $name ) use ( $orders ) {
	return trailingslashit( sunshine_get_page_url( 'account' ) ) . SPC()->get_option( 'account_view_order_endpoint', 'order-details' ) . '/' . $orders[ $name ];
};

// An order's invoice, asked for with the key from another order's link.
$invoice = function ( $name, $key_from ) use ( $page ) {
	return add_query_arg( 'order_invoice', sunshine_get_order( $key_from )->get_invoice_key(), $page( $name ) );
};

try {
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$admin  = (int) $admins[0];

	WP_CLI::log( 'The customer' );
	$check( 'opens a link made by the photographer, logged in', 'invoice', $open( $link( 'account', $admin ), $users['customer'] ) );
	$check( 'opens a link made by the photographer, not logged in', 'invoice', $open( $link( 'account', $admin ) ) );
	$check( 'opens a link made by a payment notice, logged in', 'invoice', $open( $link( 'account', 0 ), $users['customer'] ) );
	$check( 'opens the link of a guest order', 'invoice', $open( $link( 'guest', $admin ) ) );
	$check( 'opens a link from an older email, logged in', 'invoice', $open( add_query_arg( 'order_invoice', 'a1b2c3d4e5', $page( 'account' ) ), $users['customer'] ) );
	$check( 'opens the invoice of an old order that has no key, logged in', 'invoice', $open( $link( 'keyless', $admin ), $users['customer'] ) );
	$check( 'without the key and not logged in, goes to log in', 'account page', $open( add_query_arg( 'order_invoice', 1, $page( 'account' ) ) ) );
	parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $login );
	$check( 'and comes back to the invoice after', add_query_arg( 'order_invoice', 1, wp_make_link_relative( $page( 'account' ) ) ), $login['redirect'] ?? 'nothing' );

	WP_CLI::log( 'Anyone else' );
	$check( 'logged in as another customer, no invoice', 'account page', $open( add_query_arg( 'order_invoice', 1, $page( 'account' ) ), $users['stranger'] ) );
	$check( 'with the invoice key of another order, no invoice', 'account page', $open( $invoice( 'account', $orders['other'] ) ) );
	$check( 'with the order number in a working link changed, no invoice', 'account page', $open( str_replace( '/' . $orders['account'], '/' . $orders['other'], $link( 'account', 0 ) ) ) );
	$check( 'with one letter of the key changed, no invoice', 'account page', $open( $link( 'account', 0 ) . 'x' ) );
	$check( 'with an empty key on an order that has none, no invoice', 'account page', $open( add_query_arg( 'order_invoice', '', $page( 'keyless' ) ) ) );
	$check( 'with a list as the key, no invoice', 'account page', $open( $page( 'keyless' ) . '?order_invoice[]=1' ) );
	$check( 'a forwarded invoice link does not open the order too', 'account page', $open( remove_query_arg( 'order_invoice', $link( 'account', 0 ) ) ) );
	$check( 'not with the invoice key sent as the order key either', 'account page', $open( add_query_arg( 'order_key', sunshine_get_order( $orders['account'] )->get_invoice_key(), $page( 'account' ) ) ) );
	foreach ( array( 'account', 'guest' ) as $name ) {
		$key = get_post_meta( $orders[ $name ], 'order_key', true );
		foreach ( array( 0, $users['stranger'] ) as $visitor ) {
			$found = $open( add_query_arg( 'order_invoice', 1, $page( $name ) ), $visitor );
			$check( "$name order, " . ( $visitor ? 'as another customer' : 'not logged in' ) . ': sent to a plain address', 'plain', false === strpos( urldecode( $location ), $key ) ? 'plain' : 'not plain' );
		}
	}
} finally {
	foreach ( $orders as $made ) {
		wp_delete_post( $made, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $made ) {
		wp_delete_user( $made );
	}
}

WP_CLI::log( '' );
if ( $failures ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $passes, $failures ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $passes ) );
