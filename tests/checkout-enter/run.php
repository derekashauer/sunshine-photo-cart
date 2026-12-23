<?php
/**
 * What the Enter key does at checkout.
 *
 * On the Payment step, Enter has to do what the submit button does: save the order as the cart is
 * now, then run the payment method's own step. Sending the form straight away skips both, so the
 * customer gets "Invalid payment", or pays the total saved on an earlier try (issue #161). On the
 * other steps Enter still sends the step.
 *
 * Runs the real checkout script in Node with a small stand-in for jQuery and the page.
 *
 * Run on a test site, never a live store (needs node on the PATH):
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/checkout-enter/run.php
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

// The script is only printed on the checkout page.
$GLOBALS['wp_query']->is_page           = true;
$GLOBALS['wp_query']->is_singular       = true;
$GLOBALS['wp_query']->queried_object    = get_post( SPC()->get_option( 'page_checkout' ) );
$GLOBALS['wp_query']->queried_object_id = (int) SPC()->get_option( 'page_checkout' );
$GLOBALS['post']                        = $GLOBALS['wp_query']->queried_object;

ob_start();
sunshine_checkout_scripts();
$html = ob_get_clean();
if ( ! preg_match( '#<script id="sunshine-checkout-js">(.*?)</script>#s', $html, $script ) ) {
	WP_CLI::error( 'The checkout script was not printed.' );
}

$file = wp_tempnam( 'checkout-enter' );
file_put_contents( $file, $script[1] );
exec( 'node ' . escapeshellarg( __DIR__ . '/enter.js' ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $output, $code );
unlink( $file );
WP_CLI::log( implode( "\n", $output ) );
if ( 0 !== $code ) {
	WP_CLI::error( 'Enter key tests failed.' );
}
WP_CLI::success( 'Enter key tests passed.' );
