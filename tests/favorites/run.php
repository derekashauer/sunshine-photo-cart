<?php
/**
 * Favorites tests: a logged-in customer always sees every photo they favorited.
 *
 * Gallery passwords are remembered only in the browser. A customer who favorited photos in a
 * password gallery, then logged in on another device (or the photographer switched into their
 * account), saw an empty favorites list and could not add those photos to the cart. They could
 * only favorite the photos after getting into the gallery, so the list now shows every saved
 * favorite, and a favorited photo opens and can be bought without the password. The rest of the
 * gallery stays locked.
 *
 * The selection tray shows where photos are, not on the cart, checkout and account pages, where it
 * covered the cart's totals (issue #126). Checked with real requests as a logged-out visitor.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/favorites/run.php
 *
 * Makes three galleries, some photo records (no files) and one customer, and deletes them all
 * at the end. The selection tray setting is put back as it was.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_fav_t'] = array(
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
function spc_fav_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_fav_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_fav_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * Make a gallery with photo records in it (no files).
 *
 * @param string $title Gallery name.
 * @param int    $count How many photos.
 * @param array  $meta  Gallery settings.
 * @return array Gallery ID and photo IDs.
 */
function spc_fav_make( $title, $count, $meta = array() ) {
	$gallery_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => $title,
			'post_status' => 'publish',
		)
	);
	foreach ( $meta as $key => $value ) {
		update_post_meta( $gallery_id, $key, $value );
	}
	$image_ids = array();
	for ( $i = 1; $i <= $count; $i++ ) {
		$image_ids[] = wp_insert_attachment(
			array(
				'post_title'     => "spc-favorites-test-$i",
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			'',
			$gallery_id
		);
	}
	sunshine_get_gallery( $gallery_id )->set_image_ids( $image_ids );
	return array( $gallery_id, $image_ids );
}

/**
 * IDs on the current customer's favorites list, sorted.
 *
 * @return int[]
 */
function spc_fav_list() {
	$ids = array_map(
		function ( $image ) {
			return $image->get_id();
		},
		(array) SPC()->customer->get_favorites()
	);
	sort( $ids );
	return $ids;
}

list( $locked_id, $locked ) = spc_fav_make(
	'SPC Favorites Password Gallery',
	3,
	array(
		'status'   => 'password',
		'password' => 'spc-fav-pw',
	)
);
list( $open_id, $open )     = spc_fav_make( 'SPC Favorites Open Gallery', 1 );
list( $expired_id, $old )   = spc_fav_make( 'SPC Favorites Expired Gallery', 1, array( 'end_date' => time() - DAY_IN_SECONDS ) );

$customer_id = wp_insert_user(
	array(
		'user_login' => 'spc_fav_test_' . wp_generate_password( 6, false ),
		'user_email' => 'spc-fav-test-' . wp_generate_password( 6, false ) . '@example.invalid',
		'user_pass'  => wp_generate_password(),
		'role'       => 'sunshine_customer',
	)
);
// The customer favorited two photos in the password gallery, one in an open gallery and one in a
// gallery that has since expired. A photo that has since been deleted is also on the list.
$deleted = wp_insert_attachment(
	array(
		'post_title'     => 'spc-favorites-test-deleted',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	'',
	$open_id
);
update_user_meta( $customer_id, 'sunshine_favorites', array( $locked[0], $locked[1], $open[0], $old[0], $deleted ) );
wp_delete_attachment( $deleted, true );

// A new login: nothing unlocked in this browser.
SPC()->session->delete( 'gallery_passwords' );
wp_set_current_user( $customer_id );
SPC()->customer = new SPC_Customer( $customer_id );

WP_CLI::log( 'Favorites list after a new login' );
$expected = array( $locked[0], $locked[1], $open[0], $old[0] );
sort( $expected );
spc_fav_check( 'every saved favorite shows, whatever the gallery lock', spc_fav_list() === $expected, wp_json_encode( spc_fav_list() ) );
spc_fav_check( 'the deleted photo is not on the list', ! in_array( $deleted, spc_fav_list(), true ) );

WP_CLI::log( 'Opening and buying' );
spc_fav_check( 'a favorite in the password gallery opens without the password', sunshine_get_image( $locked[0] )->can_access() );
spc_fav_check( 'the password page is not shown for that favorite', ! array_filter( sunshine_get_gallery_access_fields( sunshine_get_gallery( $locked_id ), true ) ) );
spc_fav_check( 'that favorite can be added to the cart', sunshine_get_gallery( $locked_id )->can_purchase( true ) );
spc_fav_check( 'a photo that is not a favorite still needs the password', ! sunshine_get_image( $locked[2] )->can_access() );
spc_fav_check( 'the gallery itself still needs the password', ! sunshine_get_gallery( $locked_id )->can_access() );
spc_fav_check( 'the gallery page still asks for the password', sunshine_get_gallery_access_fields( sunshine_get_gallery( $locked_id ) )['password'] );
spc_fav_check( 'a favorite in an expired gallery still shows but can\'t be bought', in_array( $old[0], spc_fav_list(), true ) && ! sunshine_get_gallery( $expired_id )->can_purchase( true ) );

// "Add all favorites to cart", the package photo picker and sharing use only the favorites that
// can be bought, so an expired one first in the list can't make a package fail.
$buyable = array_map(
	function ( $image ) {
		return $image->get_id();
	},
	sunshine_get_accessible_favorites()
);
sort( $buyable );
$expected_buyable = array( $locked[0], $locked[1], $open[0] );
sort( $expected_buyable );
spc_fav_check( 'favorites for the cart leave out only the expired one', $buyable === $expected_buyable, wp_json_encode( $buyable ) );

WP_CLI::log( 'Selection tray' );
$saved_tray = get_option( 'sunshine_enable_selection_tray' );
update_option( 'sunshine_enable_selection_tray', '1' );
$shortcode_page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'SPC Favorites Shortcode Page',
		'post_status'  => 'publish',
		'post_content' => '[sunshine_gallery id="' . $open_id . '"]',
	)
);
$home_url       = get_permalink( SPC()->get_page( 'home' ) );
wp_set_current_user( 0 );
$search_url = add_query_arg(
	array(
		'sunshine_search'       => 'spc-favorites',
		'sunshine_search_nonce' => wp_create_nonce( 'sunshine_search' ),
	),
	$home_url
);
foreach ( array(
	'the galleries list'                           => array( $home_url, true ),
	'a gallery'                                    => array( get_permalink( $open_id ), true ),
	'a photo'                                      => array( get_permalink( $open[0] ), true ),
	'a gallery store'                              => array( sunshine_get_gallery( $open_id )->get_store_url(), true ),
	'search results'                               => array( $search_url, true ),
	'a page with the [sunshine_gallery] shortcode' => array( get_permalink( $shortcode_page ), true ),
	'favorites'                                    => array( sunshine_get_page_url( 'favorites' ), false ),
	'the cart'                                     => array( sunshine_get_page_url( 'cart' ), false ),
	'checkout'                                     => array( sunshine_get_page_url( 'checkout' ), false ),
	'the account page'                             => array( sunshine_get_page_url( 'account' ), false ),
) as $where => $case ) {
	$response = wp_remote_get(
		$case[0],
		array(
			'sslverify' => false,
			'timeout'   => 60,
		)
	);
	$html     = wp_remote_retrieve_body( $response );
	$found    = false !== strpos( $html, 'id="sunshine--selection-tray-widget"' );
	spc_fav_check( ( $case[1] ? 'the tray is on ' : 'no tray on ' ) . $where, false !== strpos( $html, 'Powered by Sunshine Photo Cart' ) && $found === $case[1], wp_remote_retrieve_response_code( $response ) . ' ' . $case[0] );
}
wp_delete_post( $shortcode_page, true );
if ( false === $saved_tray ) {
	delete_option( 'sunshine_enable_selection_tray' );
} else {
	update_option( 'sunshine_enable_selection_tray', $saved_tray );
}

// Clean up.
wp_set_current_user( 0 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $customer_id );
foreach ( array_merge( $locked, $open, $old ) as $image_id ) {
	wp_delete_attachment( $image_id, true );
}
foreach ( array( $locked_id, $open_id, $expired_id ) as $gallery_id ) {
	wp_delete_post( $gallery_id, true );
}

$t = $GLOBALS['spc_fav_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
