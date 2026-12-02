<?php
/**
 * Order status list tests: the "completed" list has its own filter.
 *
 * The completed list, sunshine_order_statuses_completed(), ran the sunshine_order_statuses_paid filter (issue #16),
 * so a filter on the completed list did nothing, and code adding a custom status to the paid
 * list (the documented way to make a status count as paid) also changed the completed list.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/orders/run.php
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_ord_t'] = array(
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
function spc_ord_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_ord_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_ord_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

WP_CLI::log( 'Completed statuses' );
spc_ord_check( 'by default, Pickup and Shipped are completed', array( 'pickup', 'shipped' ) === sunshine_order_statuses_completed(), wp_json_encode( sunshine_order_statuses_completed() ) );

$add_paid = function ( $statuses ) {
	$statuses[] = 'in-production';
	return $statuses;
};
add_filter( 'sunshine_order_statuses_paid', $add_paid );
spc_ord_check( 'a custom paid status is added to the paid list', in_array( 'in-production', sunshine_order_statuses_paid(), true ) );
spc_ord_check( 'a custom paid status does not change the completed list', array( 'pickup', 'shipped' ) === sunshine_order_statuses_completed(), wp_json_encode( sunshine_order_statuses_completed() ) );
spc_ord_check( 'a custom paid status does not count as completed', ! sunshine_order_is_completed( 'in-production' ) );
remove_filter( 'sunshine_order_statuses_paid', $add_paid );

$add_completed = function ( $statuses ) {
	$statuses[] = 'delivered';
	return $statuses;
};
add_filter( 'sunshine_order_statuses_completed', $add_completed );
spc_ord_check( 'the completed filter adds a status to the completed list', array( 'pickup', 'shipped', 'delivered' ) === sunshine_order_statuses_completed(), wp_json_encode( sunshine_order_statuses_completed() ) );
spc_ord_check( 'that status counts as completed', sunshine_order_is_completed( 'delivered' ) );
spc_ord_check( 'the completed filter does not change the paid list', ! in_array( 'delivered', sunshine_order_statuses_paid(), true ) );
remove_filter( 'sunshine_order_statuses_completed', $add_completed );

$t = $GLOBALS['spc_ord_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
