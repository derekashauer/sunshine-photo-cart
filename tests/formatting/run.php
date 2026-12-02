<?php
/**
 * Price formatting tests: prices show every digit, whatever separators the store uses.
 *
 * The price formatter, sunshine_format_amount(), drops a trailing ".00" so 12.00 shows as 12. That clean-up must only
 * ever touch zero cents at the very end. With the Decimal Separator setting left empty (common
 * for forint, yen and other currencies without cents) it used to strip every "00" in the price,
 * so 3000 Ft showed as 3.0 Ft (issue #30, HelpScout #11766).
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/formatting/run.php
 *
 * Settings are changed for this run only, through filters. Nothing is saved.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_fmt_t'] = array(
	'passes'   => 0,
	'failures' => 0,
);
/**
 * Record one check and print it.
 *
 * @param string $what     What is checked.
 * @param string $expected Expected text.
 * @param string $actual   What came out.
 */
function spc_fmt_check( $what, $expected, $actual ) {
	if ( $expected === $actual ) {
		++$GLOBALS['spc_fmt_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_fmt_t']['failures'];
		WP_CLI::log( "  FAIL  $what (expected '$expected', got '$actual')" );
	}
}

/**
 * Use these store settings until the next call.
 *
 * @param string $currency  Currency code.
 * @param string $thousands Thousands separator.
 * @param string $decimal   Decimal separator.
 */
function spc_fmt_store( $currency, $thousands, $decimal ) {
	$settings = array(
		'currency'                     => $currency,
		'currency_thousands_separator' => $thousands,
		'currency_decimal_separator'   => $decimal,
	);
	foreach ( $settings as $key => $value ) {
		remove_all_filters( 'pre_option_sunshine_' . $key );
		add_filter(
			'pre_option_sunshine_' . $key,
			function () use ( $value ) {
				return $value;
			}
		);
	}
}

WP_CLI::log( 'Forint, thousands "." and no decimal separator (the reported store)' );
spc_fmt_store( 'HUF', '.', '' );
spc_fmt_check( '3000 shows as 3.000', '3.000', sunshine_format_amount( 3000 ) );
spc_fmt_check( '9000 shows as 9.000', '9.000', sunshine_format_amount( 9000 ) );
spc_fmt_check( '1000000 shows as 1.000.000', '1.000.000', sunshine_format_amount( 1000000 ) );
spc_fmt_check( '2500 shows as 2.500', '2.500', sunshine_format_amount( 2500 ) );

WP_CLI::log( 'Yen, thousands "," and no decimal separator' );
spc_fmt_store( 'JPY', ',', '' );
spc_fmt_check( '10000 shows as 10,000', '10,000', sunshine_format_amount( 10000 ) );

WP_CLI::log( 'Dollars, thousands "," and decimal "."' );
spc_fmt_store( 'USD', ',', '.' );
spc_fmt_check( '3000 drops its zero cents: 3,000', '3,000', sunshine_format_amount( 3000 ) );
spc_fmt_check( '12.5 keeps its cents: 12.50', '12.50', sunshine_format_amount( 12.5 ) );
spc_fmt_check( '1005 keeps its digits: 1,005', '1,005', sunshine_format_amount( 1005 ) );
spc_fmt_check( '2000.05 keeps its cents: 2,000.05', '2,000.05', sunshine_format_amount( 2000.05 ) );

WP_CLI::log( 'Euros, thousands "." and decimal ","' );
spc_fmt_store( 'EUR', '.', ',' );
spc_fmt_check( '3000 drops its zero cents: 3.000', '3.000', sunshine_format_amount( 3000 ) );
spc_fmt_check( '1000.5 keeps its cents: 1.000,50', '1.000,50', sunshine_format_amount( 1000.5 ) );

WP_CLI::log( 'A currency with three decimals (set by a filter)' );
spc_fmt_store( 'USD', ',', '.' );
$three = function () {
	return 3;
};
add_filter( 'sunshine_currency_decimal_count', $three );
spc_fmt_check( '1 drops its zero decimals: 1', '1', sunshine_format_amount( 1 ) );
spc_fmt_check( '1.5 keeps its decimals: 1.500', '1.500', sunshine_format_amount( 1.5 ) );
remove_filter( 'sunshine_currency_decimal_count', $three );

$t = $GLOBALS['spc_fmt_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
