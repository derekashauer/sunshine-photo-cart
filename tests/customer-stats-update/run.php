<?php
/**
 * The 3.8.4 update fixes each customer's saved order count AND order total.
 *
 * The Customers screen shows these saved numbers. Older versions counted unpaid orders and left
 * some totals at 0, so a customer could show "1 order, $0". After the update, both numbers must
 * match the orders that count as sales: paid ones, and refunded ones with money kept.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/customer-stats-update/run.php
 *
 * Makes four customers named spc-stats-test-*@example.com and their orders, runs the update,
 * and deletes them at the end. It runs the whole 3.8.4 update, so it also re-saves every other
 * customer's numbers on the site and saves gallery email lists in lowercase.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}
if ( ! class_exists( 'SPC_Update' ) ) {
	include_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/class-update.php';
}

$spc_stats_failures = 0;
$spc_stats_users    = array();
$spc_stats_orders   = array();

/**
 * Make a test order for a customer.
 *
 * @param int    $customer_id Customer.
 * @param string $status      Order status slug.
 * @param float  $total       Order total.
 * @param array  $refunds     Refund amounts.
 * @return int Order ID.
 */
function spc_stats_order( $customer_id, $status, $total, $refunds = array() ) {
	$id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-order',
			'post_status' => 'publish',
			'post_title'  => 'spc-stats-test order',
		)
	);
	update_post_meta( $id, 'customer_id', $customer_id );
	update_post_meta( $id, 'total', $total );
	if ( $refunds ) {
		$list = array();
		foreach ( $refunds as $amount ) {
			$list[] = array(
				'amount' => $amount,
				'reason' => '',
			);
		}
		update_post_meta( $id, 'refunds', $list );
	}
	wp_set_object_terms( $id, $status, 'sunshine-order-status' );
	$GLOBALS['spc_stats_orders'][] = $id;
	return $id;
}

foreach ( array( 'a', 'b', 'c', 'd' ) as $letter ) {
	$spc_stats_users[ $letter ] = wp_insert_user(
		array(
			'user_login' => 'spc-stats-test-' . $letter,
			'user_email' => 'spc-stats-test-' . $letter . '@example.com',
			'user_pass'  => wp_generate_password(),
			'role'       => 'sunshine_customer',
		)
	);
}

// A: two paid orders and one pending. Saved as 3 orders, $0.
spc_stats_order( $spc_stats_users['a'], 'new', 20.00 );
spc_stats_order( $spc_stats_users['a'], 'shipped', 15.50 );
spc_stats_order( $spc_stats_users['a'], 'pending', 99.00 );
update_user_meta( $spc_stats_users['a'], 'sunshine_order_count', 3 );
update_user_meta( $spc_stats_users['a'], 'sunshine_order_totals', 0 );

// B: a paid $50 order with $20 refunded, and a $30 order refunded in full. Saved as 2 orders, $80.
spc_stats_order( $spc_stats_users['b'], 'processing', 50.00, array( 20.00 ) );
spc_stats_order( $spc_stats_users['b'], 'refunded', 30.00, array( 30.00 ) );
update_user_meta( $spc_stats_users['b'], 'sunshine_order_count', 2 );
update_user_meta( $spc_stats_users['b'], 'sunshine_order_totals', 80 );

// C: a $40 order marked Refunded, but only $10 went back. Nothing saved yet.
spc_stats_order( $spc_stats_users['c'], 'refunded', 40.00, array( 10.00 ) );

// D: no orders left. Saved as 1 order, $25.
update_user_meta( $spc_stats_users['d'], 'sunshine_order_count', 1 );
update_user_meta( $spc_stats_users['d'], 'sunshine_order_totals', 25 );

// E: had a paid order, then the account was deleted. The order keeps E's ID.
require_once ABSPATH . 'wp-admin/includes/user.php';
$spc_stats_deleted = wp_insert_user(
	array(
		'user_login' => 'spc-stats-test-e',
		'user_email' => 'spc-stats-test-e@example.com',
		'user_pass'  => wp_generate_password(),
		'role'       => 'sunshine_customer',
	)
);
spc_stats_order( $spc_stats_deleted, 'new', 10.00 );
wp_delete_user( $spc_stats_deleted );

( new SPC_Update() )->update_3_8_4();

global $wpdb;
$spc_stats_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d", $spc_stats_deleted ) );
if ( $spc_stats_rows ) {
	++$spc_stats_failures;
}
WP_CLI::log( sprintf( '  %s  nothing is saved for deleted customer E (found %d rows)', $spc_stats_rows ? 'FAIL' : 'ok  ', $spc_stats_rows ) );
$wpdb->delete( $wpdb->usermeta, array( 'user_id' => $spc_stats_deleted ) );

// Worked out by hand from the orders above.
$spc_stats_expected = array(
	'a' => array( 2, 35.50 ),
	'b' => array( 1, 30.00 ),
	'c' => array( 1, 30.00 ),
	'd' => array( 0, 0.00 ),
);
foreach ( $spc_stats_expected as $letter => $expected ) {
	$count  = (int) get_user_meta( $spc_stats_users[ $letter ], 'sunshine_order_count', true );
	$totals = (float) get_user_meta( $spc_stats_users[ $letter ], 'sunshine_order_totals', true );
	foreach ( array( array( 'order count', $expected[0], $count ), array( 'order total', $expected[1], $totals ) ) as $check ) {
		$ok = abs( $check[1] - $check[2] ) < 0.005;
		if ( ! $ok ) {
			++$spc_stats_failures;
		}
		WP_CLI::log( sprintf( '  %s  customer %s %s is %s (found %s)', $ok ? 'ok  ' : 'FAIL', strtoupper( $letter ), $check[0], $check[1], $check[2] ) );
	}
}

// The store's own recalculation (run after each order) must agree with the update.
foreach ( $spc_stats_expected as $letter => $expected ) {
	$customer = new SPC_Customer( $spc_stats_users[ $letter ] );
	$customer->recalculate_stats();
	$ok = ( (int) $customer->get_order_count() === $expected[0] && abs( (float) $customer->get_order_totals() - $expected[1] ) < 0.005 );
	if ( ! $ok ) {
		++$spc_stats_failures;
	}
	WP_CLI::log( sprintf( '  %s  customer %s recalculated by the store matches (found %s orders, %s)', $ok ? 'ok  ' : 'FAIL', strtoupper( $letter ), $customer->get_order_count(), (float) $customer->get_order_totals() ) );
}

foreach ( $spc_stats_orders as $order_id ) {
	wp_delete_post( $order_id, true );
}
foreach ( $spc_stats_users as $user_id ) {
	wp_delete_user( $user_id );
}

if ( $spc_stats_failures ) {
	WP_CLI::error( $spc_stats_failures . ' check(s) failed.' );
}
WP_CLI::success( 'All checks passed.' );
