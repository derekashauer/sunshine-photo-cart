<?php
/**
 * Which photos can go in the cart.
 *
 * A photo can be bought when the visitor can open its gallery and it's for sale: not marked
 * "Disable Purchasing", and not from a gallery that sells nothing. Photos picked for a multi-image
 * product or a package follow the same rule, come from the galleries that product allows (or the
 * customer's favorites), and a 5 photo album holds 5. The photo picker and "Add all to cart" offer
 * the same photos the cart takes. A cart someone already has is left alone.
 *
 * Every request is a real one to this site, as a logged-out visitor with their own cookies.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/cart-photos/run.php
 *
 * The Packages and Multi-Image Products parts are skipped when that add-on is off. Makes a few
 * galleries, photo records (no files) and products, and deletes them at the end.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_cp_t'] = array(
	'passes'   => 0,
	'failures' => 0,
	'made'     => array(),
	'sessions' => array(),
);

/**
 * Record one check and print it.
 *
 * @param string $what     What is checked.
 * @param mixed  $expected What it should be.
 * @param mixed  $found    What it is.
 */
function spc_cp_same( $what, $expected, $found ) {
	if ( $expected === $found ) {
		++$GLOBALS['spc_cp_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_cp_t']['failures'];
		WP_CLI::log( "  FAIL  $what (expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $found ) . ')' );
	}
}

/**
 * Make a photo record (no file).
 *
 * @param string $name       File name.
 * @param int    $gallery_id Gallery, or 0 for a file that is only in the media library.
 * @return int
 */
function spc_cp_photo( $name, $gallery_id ) {
	$image_id = wp_insert_attachment(
		array(
			'post_title'     => $name,
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		'',
		$gallery_id
	);
	update_post_meta( $image_id, 'sunshine_file_name', $name . '.jpg' );
	$GLOBALS['spc_cp_t']['made'][] = $image_id;
	return $image_id;
}

/**
 * Make a gallery with photos in it.
 *
 * @param string $name  Used for the gallery and its photos.
 * @param int    $count How many photos.
 * @param array  $meta  Gallery settings.
 * @return array Gallery ID and photo IDs.
 */
function spc_cp_gallery( $name, $count, $meta = array() ) {
	$gallery_id                    = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => 'SPC Cart Photos ' . $name,
			'post_status' => 'publish',
		)
	);
	$GLOBALS['spc_cp_t']['made'][] = $gallery_id;
	foreach ( $meta as $key => $value ) {
		update_post_meta( $gallery_id, $key, $value );
	}
	$image_ids = array();
	for ( $i = 1; $i <= $count; $i++ ) {
		$image_ids[] = spc_cp_photo( "spc-cart-$name-$i", $gallery_id );
	}
	sunshine_get_gallery( $gallery_id )->set_image_ids( $image_ids );
	return array( $gallery_id, $image_ids );
}

/**
 * Make a product for 10.00.
 *
 * @param string $type Product type.
 * @param array  $meta Product settings.
 * @return int
 */
function spc_cp_product( $type, $meta = array() ) {
	$product_id                    = wp_insert_post(
		array(
			'post_type'   => 'sunshine-product',
			'post_title'  => 'SPC Cart Photos ' . $type,
			'post_status' => 'publish',
		)
	);
	$GLOBALS['spc_cp_t']['made'][] = $product_id;
	$meta['type']                  = $type;
	$meta['price']                 = array( sunshine_get_default_price_level_id() => '10' );
	foreach ( $meta as $key => $value ) {
		update_post_meta( $product_id, $key, $value );
	}
	return $product_id;
}

/**
 * Load a page or send a form as a visitor, keeping their cookies between requests like a browser.
 *
 * @param string $url     Page.
 * @param array  $visitor Their cookies and nonce, updated in place.
 * @param array  $post    Fields to post, or empty for a normal visit.
 * @return string Page body.
 */
function spc_cp_visit( $url, &$visitor, $post = array() ) {
	$args     = array(
		'sslverify'   => false,
		'timeout'     => 60,
		'redirection' => 0,
		'cookies'     => array_values( $visitor['jar'] ),
	);
	$response = $post ? wp_remote_post( $url, $args + array( 'body' => $post ) ) : wp_remote_get( $url, $args );
	foreach ( wp_remote_retrieve_cookies( $response ) as $cookie ) {
		$visitor['jar'][ $cookie->name ] = $cookie;
	}
	if ( ! empty( $visitor['jar'][ SUNSHINE_SESSION_COOKIE ] ) ) {
		$visitor['session']                                     = strtok( urldecode( $visitor['jar'][ SUNSHINE_SESSION_COOKIE ]->value ), '|' );
		$GLOBALS['spc_cp_t']['sessions'][ $visitor['session'] ] = true;
	}
	return (string) wp_remote_retrieve_body( $response );
}

/**
 * A new visitor who opened the open gallery, which is where the page's nonce comes from.
 *
 * @return array
 */
function spc_cp_new_visitor() {
	$visitor = array(
		'jar'     => array(),
		'session' => '',
	);
	$page    = spc_cp_visit( get_permalink( $GLOBALS['spc_cp_open_id'] ), $visitor );
	preg_match( '/"security":"([a-f0-9]{10})"/', $page, $found );
	$visitor['nonce'] = $found[1] ?? '';
	return $visitor;
}

/**
 * Send one of the gallery's own requests.
 *
 * @param array  $visitor Visitor.
 * @param string $action  Request name.
 * @param array  $fields  Its fields.
 * @return array The reply.
 */
function spc_cp_ajax( &$visitor, $action, $fields = array() ) {
	$fields['action']   = $action;
	$fields['security'] = $visitor['nonce'];
	return (array) json_decode( spc_cp_visit( admin_url( 'admin-ajax.php' ), $visitor, $fields ), true );
}

/**
 * What the visitor's cart holds, read from the database.
 *
 * @param array $visitor Visitor.
 * @return array
 */
function spc_cp_cart( $visitor ) {
	global $wpdb;
	$data = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}sunshine_sessions WHERE session_id = %s", $visitor['session'] ) ) );
	return empty( $data['cart'] ) ? array() : array_values( (array) json_decode( $data['cart'], true ) );
}

/**
 * The photos on the cart's lines.
 *
 * @param array $visitor Visitor.
 * @return int[]
 */
function spc_cp_cart_photos( $visitor ) {
	return array_map( 'intval', wp_list_pluck( spc_cp_cart( $visitor ), 'image_id' ) );
}

/**
 * The photos a picker's HTML offers, out of the ones asked about.
 *
 * @param string $html      From a picker request.
 * @param int[]  $image_ids Photos to look for.
 * @return int[]
 */
function spc_cp_offered( $html, $image_ids ) {
	return array_values(
		array_filter(
			$image_ids,
			function ( $image_id ) use ( $html ) {
				return false !== strpos( (string) $html, 'value="' . $image_id . '"' );
			}
		)
	);
}

/**
 * Delete what this run made.
 */
function spc_cp_clean_up() {
	global $wpdb;
	foreach ( array_keys( $GLOBALS['spc_cp_t']['sessions'] ) as $session_id ) {
		$wpdb->delete( $wpdb->prefix . 'sunshine_sessions', array( 'session_id' => $session_id ) );
	}
	foreach ( $GLOBALS['spc_cp_t']['made'] as $post_id ) {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			wp_delete_attachment( $post_id, true );
		} else {
			wp_delete_post( $post_id, true );
		}
	}
	update_option( 'sunshine_show_image_data', $GLOBALS['spc_cp_image_data'] );
}

// Photo names only show with Thumbnail Content on.
$GLOBALS['spc_cp_image_data'] = get_option( 'sunshine_show_image_data' );
update_option( 'sunshine_show_image_data', 'filename' );

list( $open_id, $open ) = spc_cp_gallery( 'open', 7 );

$GLOBALS['spc_cp_open_id'] = $open_id;
$not_for_sale              = $open[6];
$for_sale                  = array_slice( $open, 0, 6 );
update_post_meta( $not_for_sale, 'sunshine_disable_purchase', 1 ); // What the box on the photo's screen saves.

list( , $other )    = spc_cp_gallery( 'other', 2 );
list( , $no_sales ) = spc_cp_gallery( 'nosales', 1, array( 'disable_products' => 1 ) );
list( , $locked )   = spc_cp_gallery(
	'locked',
	1,
	array(
		'status'   => 'password',
		'password' => wp_generate_password( 12, false ),
	)
);
$loose              = spc_cp_photo( 'spc-cart-loose', 0 );

$print     = spc_cp_product( 'print' );
$album     = spc_cp_product(
	'multi-image',
	array(
		'image_count'     => 5,
		'allowed_sources' => array( 'current' ),
	)
);
$album_any = spc_cp_product(
	'multi-image',
	array(
		'image_count'     => 5,
		'allowed_sources' => array( 'any' ),
	)
);
$package   = spc_cp_product(
	'package',
	array(
		'allowed_sources' => array( 'current' ),
		'package'         => array(
			array(
				'product' => $print,
				'qty'     => 2,
			),
		),
	)
);

$cart_url = sunshine_get_page_url( 'cart' );
$add      = 'sunshine_modal_add_item_to_cart';
$add_many = 'sunshine_modal_add_favorites_to_cart';

WP_CLI::log( 'One photo' );
$refused = array(
	'in a password gallery'             => $locked[0],
	'marked not for sale'               => $not_for_sale,
	'in a gallery that sells nothing'   => $no_sales[0],
	'that is only in the media library' => $loose,
);
foreach ( $refused as $what => $image_id ) {
	$visitor = spc_cp_new_visitor();
	$reply   = spc_cp_ajax(
		$visitor,
		$add,
		array(
			'product_id' => $print,
			'image_id'   => $image_id,
		)
	);
	spc_cp_same( "a photo $what can't be added", array( false, array() ), array( $reply['success'] ?? null, spc_cp_cart_photos( $visitor ) ) );
	spc_cp_visit(
		add_query_arg(
			array(
				'sunshine_action' => 'add_to_cart',
				'product_id'      => $print,
				'image_id'        => $image_id,
			),
			$cart_url
		),
		$visitor
	);
	spc_cp_same( '  nor with an add to cart link', array(), spc_cp_cart_photos( $visitor ) );
}
$visitor = spc_cp_new_visitor();
$reply   = spc_cp_ajax(
	$visitor,
	$add,
	array(
		'product_id' => $print,
		'image_id'   => $open[0],
	)
);
spc_cp_same( 'a photo that is for sale goes in the cart', array( true, array( $open[0] ) ), array( $reply['success'] ?? null, spc_cp_cart_photos( $visitor ) ) );
spc_cp_visit(
	add_query_arg(
		array(
			'sunshine_action' => 'add_to_cart',
			'product_id'      => $print,
			'image_id'        => $open[1],
		),
		$cart_url
	),
	$visitor
);
spc_cp_same( '  also with an add to cart link', array( $open[0], $open[1] ), spc_cp_cart_photos( $visitor ) );

WP_CLI::log( 'Several photos at once' );
$visitor = spc_cp_new_visitor();
$reply   = spc_cp_ajax(
	$visitor,
	$add_many,
	array(
		'product_id' => $print,
		'imageIds'   => implode( ',', array( $open[0], $locked[0], $not_for_sale, $loose, $open[1] ) ),
	)
);
spc_cp_same( 'only the ones for sale are added', array( $open[0], $open[1] ), spc_cp_cart_photos( $visitor ) );
spc_cp_same( 'the reply does not name a photo in a password gallery', false, strpos( wp_json_encode( $reply ), 'spc-cart-locked' ) );
$visitor = spc_cp_new_visitor();
$reply   = spc_cp_ajax(
	$visitor,
	$add,
	array(
		'product_id' => $print,
		'gallery_id' => $open_id,
		'options'    => array( 'images' => implode( ',', array( $open[0], $locked[0], $not_for_sale, $loose ) ) ),
	)
);
spc_cp_same( 'the same for photos picked in the gallery store', array( $open[0] ), spc_cp_cart_photos( $visitor ) );

WP_CLI::log( 'A 5 photo album' );
/**
 * Add an album from the open gallery's store with these photos, and say which ones the cart kept.
 *
 * @param int   $product_id Album.
 * @param int[] $image_ids  Photos.
 * @return int[]|false False when the album was refused.
 */
function spc_cp_add_album( $product_id, $image_ids ) {
	$visitor = spc_cp_new_visitor();
	$reply   = spc_cp_ajax(
		$visitor,
		'sunshine_modal_add_item_to_cart',
		array(
			'product_id' => $product_id,
			'gallery_id' => $GLOBALS['spc_cp_open_id'],
			'options'    => array( 'images' => implode( ',', $image_ids ) ),
		)
	);
	$cart    = spc_cp_cart( $visitor );
	return empty( $reply['success'] ) ? false : $cart[0]['options']['images'];
}
$five = array_slice( $open, 0, 5 );
spc_cp_same( 'holds the 5 photos a customer picked', $five, spc_cp_add_album( $album, $five ) );
spc_cp_same( 'holds the same photo more than once', array( $open[0], $open[0], $open[1] ), spc_cp_add_album( $album, array( $open[0], $open[0], $open[1] ) ) );
spc_cp_same( 'holds 5 when 500 are sent', $five, spc_cp_add_album( $album, array_merge( ...array_fill( 0, 100, $five ) ) ) );
spc_cp_same( 'does not take a photo marked not for sale', false, spc_cp_add_album( $album, array( $open[0], $not_for_sale ) ) );
spc_cp_same( 'does not take a photo from a gallery that sells nothing', false, spc_cp_add_album( $album_any, array( $open[0], $no_sales[0] ) ) );
spc_cp_same( 'does not take a photo from a gallery it is not allowed in', false, spc_cp_add_album( $album, array( $open[0], $other[0] ) ) );
spc_cp_same( 'takes it when any gallery is allowed', array( $open[0], $other[0] ), spc_cp_add_album( $album_any, array( $open[0], $other[0] ) ) );

WP_CLI::log( 'Favorites' );
$visitor = spc_cp_new_visitor();
spc_cp_ajax( $visitor, 'sunshine_add_to_favorites', array( 'image_id' => $not_for_sale ) ); // First on the list.
spc_cp_ajax( $visitor, 'sunshine_guest_favorites_mode' );
spc_cp_ajax( $visitor, 'sunshine_add_to_favorites', array( 'image_id' => $open[0] ) );
spc_cp_ajax( $visitor, 'sunshine_add_to_favorites', array( 'image_id' => $other[0] ) );
$reply = spc_cp_ajax( $visitor, 'sunshine_modal_display', array( 'hook' => 'add_favorites_to_cart' ) );
preg_match( '/data-image-ids="([0-9,]*)"/', $reply['data']['html'] ?? '', $found );
spc_cp_same( '"Add all to cart" offers the ones for sale', $open[0] . ',' . $other[0], $found[1] ?? null );
$reply = spc_cp_ajax( $visitor, $add_many, array( 'product_id' => $print ) );
spc_cp_same( 'and adds those', array( $open[0], $other[0] ), spc_cp_cart_photos( $visitor ) );
spc_cp_same( 'without calling the other one a problem', false, isset( $reply['data']['errors'] ) );
$body = spc_cp_visit( sunshine_get_page_url( 'favorites' ), $visitor );
spc_cp_same( 'the favorites page still shows the photo that is not for sale', true, false !== strpos( $body, 'sunshine--image-' . $not_for_sale ) );
$reply = spc_cp_ajax(
	$visitor,
	$add,
	array(
		'product_id' => $album,
		'gallery_id' => $open_id,
		'options'    => array( 'images' => $open[1] . ',' . $other[0] ),
	)
);
spc_cp_same( 'an album takes a favorite from another gallery, as its picker offers', true, $reply['success'] ?? null );

WP_CLI::log( 'The photo picker' );
$visitor = spc_cp_new_visitor();
$reply   = spc_cp_ajax(
	$visitor,
	'sunshine_multi_image_select_images',
	array(
		'product_id' => $album,
		'gallery_id' => $open_id,
	)
);
spc_cp_same( 'lists the 6 photos for sale out of 7', $for_sale, spc_cp_offered( $reply['data']['html'] ?? '', $open ) );
$reply = spc_cp_ajax(
	$visitor,
	'sunshine_multi_image_select_gallery_images',
	array(
		'product_id' => $album,
		'gallery_id' => $open_id,
	)
);
spc_cp_same( 'the same after switching galleries', $for_sale, spc_cp_offered( $reply['data']['html'] ?? '', $open ) );
$reply = spc_cp_ajax(
	$visitor,
	'sunshine_multi_image_select_images_item',
	array(
		'ref'                => 'store-images',
		'key'                => 0,
		'selected_image_ids' => array( $open[0], $not_for_sale, $locked[0], $loose, $other[0] ),
	)
);
spc_cp_same( 'in the store, counts the picked photos that are for sale', array( $open[0], $other[0] ), wp_list_pluck( $reply['data'] ?? array(), 'id' ) );

if ( class_exists( 'SPC_Package_Product' ) ) {
	WP_CLI::log( 'A package of 2 prints' );
	$visitor = spc_cp_new_visitor();
	$reply   = spc_cp_ajax(
		$visitor,
		$add,
		array(
			'product_id' => $package,
			'image_id'   => $open[0],
		)
	);
	$line    = $reply['data']['item']['hash'] ?? '';

	/**
	 * Pick photos for the package, the request the picker sends on every change.
	 *
	 * @param array  $visitor   Visitor.
	 * @param string $line      Cart line.
	 * @param int[]  $image_ids Photos.
	 * @return array The photos the picker shows as picked, and the ones on the cart line.
	 */
	function spc_cp_pick( &$visitor, $line, $image_ids ) {
		$reply = spc_cp_ajax(
			$visitor,
			'sunshine_multi_image_select_images_item',
			array(
				'ref'                => $line,
				'key'                => 0,
				'selected_image_ids' => $image_ids,
			)
		);
		$cart  = spc_cp_cart( $visitor );
		return array( wp_list_pluck( $reply['data'] ?? array(), 'id' ), $cart[0]['meta']['package'][0]['images'] ?? array() );
	}
	spc_cp_same( 'takes the 2 photos a customer picked', array( array( $open[0], $open[1] ), array( $open[0], $open[1] ) ), spc_cp_pick( $visitor, $line, array( $open[0], $open[1] ) ) );
	spc_cp_same( 'leaves out a photo marked not for sale', array( array( $open[0] ), array( $open[0] ) ), spc_cp_pick( $visitor, $line, array( $open[0], $not_for_sale ) ) );
	spc_cp_same( 'leaves out a photo from a gallery it is not allowed in', array( array( $open[0] ), array( $open[0] ) ), spc_cp_pick( $visitor, $line, array( $other[0], $open[0] ) ) );

	$visitor = spc_cp_new_visitor();
	spc_cp_ajax( $visitor, 'sunshine_add_to_favorites', array( 'image_id' => $not_for_sale ) );
	spc_cp_ajax( $visitor, 'sunshine_guest_favorites_mode' );
	spc_cp_ajax( $visitor, 'sunshine_add_to_favorites', array( 'image_id' => $other[0] ) );
	$reply = spc_cp_ajax( $visitor, $add_many, array( 'product_id' => $package ) );
	spc_cp_same( 'can be started from favorites when the first one is not for sale', true, $reply['success'] ?? null );
	$reply = spc_cp_ajax(
		$visitor,
		'sunshine_multi_image_select_images',
		array(
			'product_id'        => $print,
			'source_product_id' => $package,
			'gallery_id'        => $open_id,
		)
	);
	spc_cp_same( 'and its picker offers only the favorite that is for sale', array( $other[0] ), spc_cp_offered( $reply['data']['html'] ?? '', array( $not_for_sale, $other[0] ) ) );
} else {
	WP_CLI::log( 'SKIP a package: the Packages add-on is off' );
}

if ( function_exists( 'sunshine_modal_multi_image_select_save' ) ) {
	WP_CLI::log( 'Changing an album\'s photos from the cart' );
	$visitor = spc_cp_new_visitor();
	$reply   = spc_cp_ajax(
		$visitor,
		$add,
		array(
			'product_id' => $album,
			'gallery_id' => $open_id,
			'options'    => array( 'images' => (string) $open[0] ),
		)
	);
	$line    = $reply['data']['item']['hash'] ?? '';
	$reply   = spc_cp_ajax(
		$visitor,
		'sunshine_modal_display',
		array(
			'hook' => 'multi_image_product_images_edit',
			'item' => $line,
		)
	);
	spc_cp_same( 'the window lists the 6 photos for sale', $for_sale, spc_cp_offered( $reply['data']['html'] ?? '', $open ) );
	spc_cp_ajax( $visitor, 'sunshine_modal_multi_image_select_save', array( 'images' => array( $open[1], $not_for_sale, $other[0], $open[2] ) ) );
	spc_cp_same( 'and only those are saved', array( $open[1], $open[2] ), spc_cp_cart( $visitor )[0]['options']['images'] );
} else {
	WP_CLI::log( 'SKIP changing an album: the Multi-Image Products add-on is off' );
}

WP_CLI::log( 'A cart someone already has' );
$visitor = spc_cp_new_visitor();
spc_cp_ajax(
	$visitor,
	$add,
	array(
		'product_id' => $print,
		'image_id'   => $open[3],
	)
);
spc_cp_ajax(
	$visitor,
	$add,
	array(
		'product_id' => $album,
		'gallery_id' => $open_id,
		'options'    => array( 'images' => $open[3] . ',' . $open[4] ),
	)
);
update_post_meta( $open[3], 'sunshine_disable_purchase', 1 );
$body = spc_cp_visit( $cart_url, $visitor );
$cart = spc_cp_cart( $visitor );
spc_cp_same( 'keeps a photo that is marked not for sale later', array( $open[3], array( $open[3], $open[4] ) ), array( $cart[0]['image_id'] ?? null, $cart[1]['options']['images'] ?? null ) );
spc_cp_same( 'and shows it', true, false !== strpos( $body, 'spc-cart-open-4' ) );
delete_post_meta( $open[3], 'sunshine_disable_purchase' );

spc_cp_clean_up();

$t = $GLOBALS['spc_cp_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
