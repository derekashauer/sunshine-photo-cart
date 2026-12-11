<?php
/**
 * Gallery tests: the photo count after deletes, uploading a file that isn't a photo, and the Cover
 * design's copy of the cover photo.
 *
 * - A gallery keeps its photos in a list, and its count is that list's length. A photo deleted
 *   outside Sunshine's gallery screen (Media Library, WP-CLI, another plugin) stayed on the list,
 *   so the count stayed too high (issue #71).
 * - The gallery uploader sent back nothing for a file that isn't a photo, such as a PDF the
 *   Digital Downloads add-on allows, so the screen threw a JavaScript error and never said what
 *   happened to the file (issue #87). The file is kept: Digital Downloads sends it along with the
 *   photo of the same name.
 * - A delete the host stopped partway left the photo's files on the server with no record to find
 *   them by (issue #71).
 * - "Order images shot" skipped the camera's capture time, and mixed dates with and without a time
 *   zone (issue #86).
 * - A gallery with no price level saved showed the first level in the list, not the one it was
 *   priced from, and saving the gallery switched it to that level (issue #39).
 * - Regenerate left a few photos with their old look and didn't say which (issue #85). It could also
 *   delete another photo's original: smith-alex.jpg when it redid smith.jpg.
 * - Saving a gallery in the Cover design tried to make the cover photo's copy twice, and for a small
 *   photo did it again on every save (issue #14).
 *
 * The Media Library delete and the upload are real requests to this site.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/galleries/run.php
 *
 * Makes some galleries and photo records, a few tiny files, two plain JPEGs and two price levels,
 * uploads one small PDF, and deletes them all at the end. The upload check is skipped when Digital
 * Downloads is not active. Needs an administrator account.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_gal_t'] = array(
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
function spc_gal_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_gal_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_gal_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * A gallery's photo list, read fresh.
 *
 * @param int $gallery_id Gallery.
 * @return int[]
 */
function spc_gal_ids( $gallery_id ) {
	wp_cache_delete( $gallery_id, 'post_meta' );
	return array_map( 'intval', sunshine_get_gallery( $gallery_id )->get_image_ids() );
}

/**
 * Make a gallery with photo records in it (no files).
 *
 * @param string $title Gallery name.
 * @param int    $count How many photos.
 * @return array Gallery ID and photo IDs.
 */
function spc_gal_make( $title, $count ) {
	$gallery_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => $title,
			'post_status' => 'publish',
		)
	);
	$image_ids  = array();
	for ( $i = 1; $i <= $count; $i++ ) {
		$image_ids[] = wp_insert_attachment(
			array(
				'post_title'     => "spc-gallery-test-$i",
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

$admins  = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
$admin   = $admins[0];
$expires = time() + HOUR_IN_SECONDS;
$token   = WP_Session_Tokens::get_instance( $admin->ID )->create( $expires );
$jar     = array();
foreach ( array(
	SECURE_AUTH_COOKIE => 'secure_auth',
	AUTH_COOKIE        => 'auth',
	LOGGED_IN_COOKIE   => 'logged_in',
) as $name => $scheme ) {
	$jar[] = new WP_Http_Cookie(
		array(
			'name'  => $name,
			'value' => wp_generate_auth_cookie( $admin->ID, $expires, $scheme, $token ),
		)
	);
}
// Nonces for this admin's login session.
$_COOKIE[ LOGGED_IN_COOKIE ] = $jar[2]->value;
wp_set_current_user( $admin->ID );

WP_CLI::log( 'Photo count after deletes' );
list( $gallery_id, $image_ids ) = spc_gal_make( 'SPC Count Test Gallery', 4 );
list( $other_id, $other_ids )   = spc_gal_make( 'SPC Count Test Other Gallery', 1 );
spc_gal_check( 'the gallery starts with 4 photos', 4 === sunshine_get_gallery( $gallery_id )->get_image_count() );

// Deleted from the Media Library: the same request the Delete permanently link sends.
$response = wp_remote_post(
	admin_url( 'admin-ajax.php' ),
	array(
		'sslverify' => false,
		'timeout'   => 60,
		'cookies'   => $jar,
		'body'      => array(
			'action'      => 'delete-post',
			'id'          => $image_ids[1],
			'_ajax_nonce' => wp_create_nonce( 'delete-post_' . $image_ids[1] ),
		),
	)
);
clean_post_cache( $image_ids[1] );
spc_gal_check( 'the Media Library deleted the photo', null === get_post( $image_ids[1] ), wp_remote_retrieve_body( $response ) );
spc_gal_check( 'a photo deleted in the Media Library comes off the gallery', array( $image_ids[0], $image_ids[2], $image_ids[3] ) === spc_gal_ids( $gallery_id ), wp_json_encode( spc_gal_ids( $gallery_id ) ) );
spc_gal_check( 'the count goes down to 3', 3 === sunshine_get_gallery( $gallery_id )->get_image_count() );

// Deleted by code (WP-CLI's "wp post delete" calls the same function).
wp_delete_attachment( $image_ids[3], true );
spc_gal_check( 'a photo deleted by code comes off the gallery', array( $image_ids[0], $image_ids[2] ) === spc_gal_ids( $gallery_id ), wp_json_encode( spc_gal_ids( $gallery_id ) ) );
spc_gal_check( 'the other gallery is not touched', array( $other_ids[0] ) === spc_gal_ids( $other_id ) );

// Deleted on Sunshine's own gallery screen.
spc_gal_check( 'deleting through the gallery says it worked', true === sunshine_get_gallery( $gallery_id )->delete_image( $image_ids[0] ) );
spc_gal_check( 'that photo comes off the gallery too', array( $image_ids[2] ) === spc_gal_ids( $gallery_id ), wp_json_encode( spc_gal_ids( $gallery_id ) ) );
spc_gal_check( 'deleting a photo from another gallery through this one is refused', false === sunshine_get_gallery( $gallery_id )->delete_image( $other_ids[0] ) && get_post( $other_ids[0] ) );

// An attachment that isn't in a gallery.
$loose = wp_insert_attachment(
	array(
		'post_title'     => 'spc-gallery-test-loose',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	)
);
spc_gal_check( 'an attachment outside any gallery deletes as normal', (bool) wp_delete_attachment( $loose, true ) );

WP_CLI::log( 'Uploading a file that is not a photo' );
if ( ! function_exists( 'sunshine_download_supplemental_extensions' ) ) {
	WP_CLI::log( '  skip  Digital Downloads is not active, so PDFs are refused before upload' );
} else {
	$pdf = wp_tempnam( 'spc-upload-test.pdf' );
	file_put_contents( $pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n" );
	$boundary = wp_generate_password( 24, false );
	$fields   = array(
		'action'             => 'sunshine_gallery_upload',
		'security'           => wp_create_nonce( 'sunshine_gallery_upload' ),
		'gallery_id'         => $gallery_id,
		'watermark'          => 0,
		'sunshine_upload_id' => 'spctest' . wp_rand(),
		'name'               => 'spc-upload-test.pdf',
	);
	$body     = '';
	foreach ( $fields as $name => $value ) {
		$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
	}
	$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"sunshine_gallery_image\"; filename=\"spc-upload-test.pdf\"\r\nContent-Type: application/pdf\r\n\r\n" . file_get_contents( $pdf ) . "\r\n--$boundary--\r\n";
	unlink( $pdf );
	$response = wp_remote_post(
		admin_url( 'admin-ajax.php' ),
		array(
			'sslverify' => false,
			'timeout'   => 60,
			'cookies'   => $jar,
			'headers'   => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
			'body'      => $body,
		)
	);
	$reply    = json_decode( wp_remote_retrieve_body( $response ), true );
	spc_gal_check( 'the uploader gets an answer it can read', is_array( $reply ), wp_remote_retrieve_body( $response ) );
	spc_gal_check( 'the answer says the file was kept and is not a photo', ! empty( $reply['success'] ) && ! empty( $reply['data']['extra_file'] ), wp_remote_retrieve_body( $response ) );
	spc_gal_check( 'the answer names the file', ! empty( $reply['data']['message'] ) && false !== strpos( $reply['data']['message'], 'spc-upload-test' ), isset( $reply['data']['message'] ) ? $reply['data']['message'] : '' );
	spc_gal_check( 'the gallery\'s photo list is unchanged', array( $image_ids[2] ) === spc_gal_ids( $gallery_id ), wp_json_encode( spc_gal_ids( $gallery_id ) ) );
	$folder = wp_upload_dir()['basedir'] . '/sunshine/' . $gallery_id;
	$kept   = glob( $folder . '/spc-upload-test*.pdf' );
	spc_gal_check( 'the file is kept in the gallery\'s folder, where Digital Downloads looks for it', ! empty( $kept ), $folder );
	foreach ( (array) $kept as $file ) {
		unlink( $file );
	}
	if ( is_dir( $folder ) && 2 === count( scandir( $folder ) ) ) {
		rmdir( $folder );
	}
}

// A photo's alt text on the gallery page (issue: Connect #292). A beta tester set alt text for
// screen readers and search, but the page always used the photo's title.
WP_CLI::log( 'Photo alt text' );
$show_title = function () {
	return 'title';
};
add_filter( 'pre_option_sunshine_show_image_data', $show_title );
wp_update_post(
	array(
		'ID'         => $image_ids[2],
		'post_title' => 'Barrel Racing 14',
	)
);
update_post_meta( $image_ids[2], '_wp_attachment_image_alt', 'Rider rounding the second barrel' );
$photo = sunshine_get_image( $image_ids[2] );
spc_gal_check( 'saved alt text is used on the photo', false !== strpos( $photo->output( 'sunshine-thumbnail', false ), 'alt="Rider rounding the second barrel"' ), $photo->output( 'sunshine-thumbnail', false ) );
// The test photos have no files, so give the cart item an image address to print.
$cart_image_url = function () {
	return 'https://example.com/photo.jpg';
};
add_filter( 'sunshine_cart_item_image_url', $cart_image_url );
$cart_item = new SPC_Cart_Item( array( 'image_id' => $image_ids[2] ) );
spc_gal_check( 'the cart and order emails use the saved alt text too', false !== strpos( (string) $cart_item->get_image_html( 'sunshine-thumbnail', false ), 'alt="Rider rounding the second barrel"' ), $cart_item->get_image_html( 'sunshine-thumbnail', false ) );
delete_post_meta( $image_ids[2], '_wp_attachment_image_alt' );
$cart_item = new SPC_Cart_Item( array( 'image_id' => $image_ids[2] ) );
spc_gal_check( 'with no alt text, the cart keeps its old alt (photo name and gallery)', false !== strpos( (string) $cart_item->get_image_html( 'sunshine-thumbnail', false ), 'alt="Barrel Racing 14 &mdash;' ), $cart_item->get_image_html( 'sunshine-thumbnail', false ) );
remove_filter( 'sunshine_cart_item_image_url', $cart_image_url );
$photo = sunshine_get_image( $image_ids[2] );
spc_gal_check( 'with no alt text, the photo\'s title is used, as before', false !== strpos( $photo->output( 'sunshine-thumbnail', false ), 'alt="Barrel Racing 14"' ), $photo->output( 'sunshine-thumbnail', false ) );
remove_filter( 'pre_option_sunshine_show_image_data', $show_title );

// Thumbnail Content set to Nothing hides photo names, so saved alt text stays hidden too (Derek:
// "if thumbnail content is set to nothing then show nothing").
$show_nothing = function () {
	return '';
};
add_filter( 'pre_option_sunshine_show_image_data', $show_nothing );
add_filter( 'sunshine_cart_item_image_url', $cart_image_url );
update_post_meta( $image_ids[2], '_wp_attachment_image_alt', 'Rider rounding the second barrel' );
$photo = sunshine_get_image( $image_ids[2] );
spc_gal_check( 'with Thumbnail Content set to Nothing, saved alt text isn\'t used on the photo', false !== strpos( $photo->output( 'sunshine-thumbnail', false ), 'alt=""' ), $photo->output( 'sunshine-thumbnail', false ) );
$cart_item = new SPC_Cart_Item( array( 'image_id' => $image_ids[2] ) );
spc_gal_check( 'with Thumbnail Content set to Nothing, the cart keeps its old alt', false === strpos( (string) $cart_item->get_image_html( 'sunshine-thumbnail', false ), 'Rider rounding' ) && false !== strpos( (string) $cart_item->get_image_html( 'sunshine-thumbnail', false ), 'alt=" &mdash;' ), $cart_item->get_image_html( 'sunshine-thumbnail', false ) );
delete_post_meta( $image_ids[2], '_wp_attachment_image_alt' );
remove_filter( 'sunshine_cart_item_image_url', $cart_image_url );
remove_filter( 'pre_option_sunshine_show_image_data', $show_nothing );

// Draft galleries as parents (issue #143): an event and its day galleries kept as drafts until
// the photos are ready. WordPress only offers published galleries as a parent.
WP_CLI::log( 'Draft galleries in the Parent dropdown' );
$draft_parent = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_title'  => 'SPC Draft Rodeo',
		'post_status' => 'draft',
	)
);
$draft_child  = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_title'  => 'SPC Draft Day 1',
		'post_status' => 'draft',
		'post_parent' => $draft_parent,
	)
);
require_once ABSPATH . 'wp-admin/includes/template.php';
$quick = wp_dropdown_pages(
	apply_filters(
		'quick_edit_dropdown_pages_args',
		array(
			'post_type' => 'sunshine-gallery',
			'selected'  => $draft_parent,
			'name'      => 'post_parent',
			'echo'      => 0,
		),
		false
	)
);
spc_gal_check( 'Quick Edit offers the draft gallery and has it picked', false !== strpos( $quick, 'value="' . $draft_parent . '" selected' ), $quick );
$classic = wp_dropdown_pages(
	apply_filters(
		'page_attributes_dropdown_pages_args',
		array(
			'post_type'    => 'sunshine-gallery',
			'exclude_tree' => $draft_child,
			'selected'     => $draft_parent,
			'name'         => 'parent_id',
			'echo'         => 0,
		),
		get_post( $draft_child )
	)
);
spc_gal_check( 'the classic Page Attributes box offers it too', false !== strpos( $classic, 'value="' . $draft_parent . '"' ) );
$editor_list = function () use ( $draft_child ) {
	$request = new WP_REST_Request( 'GET', '/wp/v2/sunshine-gallery' );
	$request->set_query_params(
		array(
			'per_page'       => 100,
			'exclude'        => $draft_child,
			'parent_exclude' => $draft_child,
			'_fields'        => 'id,title,parent',
			'context'        => 'edit',
		)
	);
	$response = rest_do_request( $request );
	// Someone logged out is refused (401), which gives no list at all.
	return 200 === $response->get_status() ? array_map( 'intval', wp_list_pluck( $response->get_data(), 'id' ) ) : array();
};
spc_gal_check( 'the block editor\'s Parent field offers it', in_array( $draft_parent, $editor_list(), true ) );
wp_set_current_user( 0 );
spc_gal_check( 'someone logged out never gets draft galleries from that request', ! in_array( $draft_parent, $editor_list(), true ) );
wp_set_current_user( $admin->ID );
$plain = new WP_REST_Request( 'GET', '/wp/v2/sunshine-gallery' );
$plain->set_query_params(
	array(
		'per_page' => 100,
		'context'  => 'edit',
	)
);
spc_gal_check( 'a normal gallery list still has only published galleries', ! in_array( $draft_parent, array_map( 'intval', wp_list_pluck( (array) rest_do_request( $plain )->get_data(), 'id' ) ), true ) );
wp_delete_post( $draft_child, true );
wp_delete_post( $draft_parent, true );

// A photographer deleted 294 photos at once on a slow host. About 60 files stayed on the server
// (issue #71): WordPress deletes a photo's record first and its files last, so a request the host
// stopped in between left files nothing pointed to.
WP_CLI::log( 'A delete that is stopped partway' );
$files_dir = wp_upload_dir()['basedir'] . '/sunshine/' . $gallery_id;
wp_mkdir_p( $files_dir );
$make_photo = function ( $name ) use ( $gallery_id, $files_dir ) {
	file_put_contents( "$files_dir/$name.jpg", 'original' );
	file_put_contents( "$files_dir/$name-400x300.jpg", 'small' );
	$id = wp_insert_attachment(
		array(
			'post_title'     => $name,
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		"$files_dir/$name.jpg",
		$gallery_id
	);
	wp_update_attachment_metadata(
		$id,
		array(
			'file'  => "sunshine/$gallery_id/$name.jpg",
			'sizes' => array( 'sunshine-thumbnail' => array( 'file' => "$name-400x300.jpg" ) ),
		)
	);
	sunshine_get_gallery( $gallery_id )->add_image_id( $id );
	return $id;
};
$files_of   = function ( $name ) use ( $files_dir ) {
	clearstatcache();
	return (int) file_exists( "$files_dir/$name.jpg" ) + (int) file_exists( "$files_dir/$name-400x300.jpg" );
};
$cut        = $make_photo( 'spc-cut' );
$seen       = array();
$at_plugin  = function () use ( &$seen, $cut, $gallery_id, $files_of ) {
	$seen['other plugins'] = array( $files_of( 'spc-cut' ), in_array( $cut, spc_gal_ids( $gallery_id ), true ) );
};
$at_record  = function () use ( &$seen, $files_of ) {
	$seen['record'] = $files_of( 'spc-cut' );
};
add_action( 'delete_attachment', $at_plugin, 500 );
add_action( 'delete_post', $at_record );
spc_gal_check( 'the photo starts with 2 files', 2 === $files_of( 'spc-cut' ) );
wp_delete_attachment( $cut, true );
remove_action( 'delete_attachment', $at_plugin, 500 );
remove_action( 'delete_post', $at_record );
spc_gal_check( 'stopped while another plugin works: the photo is whole and still in the gallery', array( 2, true ) === $seen['other plugins'], wp_json_encode( $seen ) );
spc_gal_check( 'its files are gone before its record is', 0 === $seen['record'], wp_json_encode( $seen ) );

// Trying again on the gallery screen, after a delete that got past the files.
$delete_again = function ( $image_id ) use ( $gallery_id, $jar ) {
	$response = wp_remote_post(
		admin_url( 'admin-ajax.php' ),
		array(
			'sslverify' => false,
			'timeout'   => 60,
			'cookies'   => $jar,
			'body'      => array(
				'action'     => 'sunshine_gallery_image_delete',
				'image_id'   => $image_id,
				'gallery_id' => $gallery_id,
				'security'   => wp_create_nonce( 'sunshine_gallery_image_delete' ),
			),
		)
	);
	$reply    = json_decode( wp_remote_retrieve_body( $response ), true );
	return ! empty( $reply['success'] );
};
spc_gal_check( 'trying again when the photo is already gone says it worked', $delete_again( $cut ) );
$half = $make_photo( 'spc-half' );
sunshine_get_gallery( $gallery_id )->remove_image_id( $half );
spc_gal_check( 'trying again when only its record is left says it worked', $delete_again( $half ) );
clean_post_cache( $half );
spc_gal_check( 'and the record is gone', null === get_post( $half ) );
spc_gal_check( 'another gallery\'s photo is still refused', ! $delete_again( $other_ids[0] ) && get_post( $other_ids[0] ) );

// Stopped right after its files were deleted, so its record is left and its name is free. A new photo
// uploaded with that name must survive deleting the old one again.
$stopped = $make_photo( 'spc-again' );
$stop    = function () {
	throw new Exception( 'The host stopped the request' );
};
add_action( 'delete_attachment', $stop, 1000 );
try {
	wp_delete_attachment( $stopped, true );
} catch ( Exception $e ) {
	remove_action( 'delete_attachment', $stop, 1000 );
}
spc_gal_check( 'stopped after the files: they are gone and the record is left', 0 === $files_of( 'spc-again' ) && get_post( $stopped ) );
$newer = $make_photo( 'spc-again' );
spc_gal_check( 'deleting the old photo again says it worked', $delete_again( $stopped ) );
spc_gal_check( 'a new photo with the same file name keeps its files', 2 === $files_of( 'spc-again' ) );
wp_delete_attachment( $newer, true );

// WPML and Polylang give a photo a record per language, all using the same files, and keep the
// files on wp_delete_file while another record uses them. This stands in for them.
$original = $make_photo( 'spc-shared' );
$copy     = wp_insert_attachment(
	array(
		'post_title'     => 'spc-shared copy',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	"$files_dir/spc-shared.jpg",
	$gallery_id
);
wp_update_attachment_metadata( $copy, wp_get_attachment_metadata( $original ) );
$keep_shared = function ( $file ) {
	global $wpdb;
	$main = preg_replace( '/-\d+x\d+(\.\w+)$/', '$1', str_replace( wp_upload_dir()['basedir'] . '/', '', $file ) );
	return $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $main ) ) ? '' : $file;
};
add_filter( 'wp_delete_file', $keep_shared );
wp_delete_attachment( $copy, true );
spc_gal_check( 'deleting a translated copy keeps the original\'s files', 2 === $files_of( 'spc-shared' ) );
wp_delete_attachment( $original, true );
spc_gal_check( 'deleting the original after it removes them', 0 === $files_of( 'spc-shared' ) );
remove_filter( 'wp_delete_file', $keep_shared );
array_map( 'unlink', glob( "$files_dir/spc-*.jpg" ) );
if ( 2 === count( scandir( $files_dir ) ) ) {
	rmdir( $files_dir );
}

// "Order images shot" (issue #86). A file with only the camera's capture time got the upload time,
// and photos taken minutes apart sorted hours apart when one date had a time zone. Every date here
// is the time on the camera's clock. The files are made by hand, so the dates in them are known.
WP_CLI::log( 'The date a photo was taken' );
require_once ABSPATH . 'wp-admin/includes/image.php';
$dated_photo = function ( $taken, $digitized, $iptc_time, $folder = '/sunshine' ) {
	$file  = wp_tempnam( 'spc-dated.jpg', $folder ? wp_upload_dir()['basedir'] . $folder . '/' : '' );
	$image = imagecreatetruecolor( 20, 20 );
	imagejpeg( $image, $file );
	if ( $iptc_time ) {
		$iptc = "\x1c\x02\x37" . pack( 'n', 8 ) . '20260512' . "\x1c\x02\x3c" . pack( 'n', strlen( $iptc_time ) ) . $iptc_time;
		file_put_contents( $file, iptcembed( $iptc, $file ) );
	}
	$dates = array_filter(
		array(
			0x9003 => $taken,
			0x9004 => $digitized,
		)
	);
	if ( $dates ) {
		// One EXIF block: a first list that points to the second, which holds the dates.
		$list = pack( 'n', count( $dates ) );
		$text = '';
		foreach ( $dates as $tag => $date ) {
			$list .= pack( 'nnNN', $tag, 2, 20, 26 + 2 + 12 * count( $dates ) + 4 + strlen( $text ) );
			$text .= $date . "\0";
		}
		$exif = "Exif\0\0MM\0\x2a" . pack( 'N', 8 ) . pack( 'nnnNNN', 1, 0x8769, 4, 1, 26, 0 ) . $list . pack( 'N', 0 ) . $text;
		$jpeg = file_get_contents( $file );
		file_put_contents( $file, substr( $jpeg, 0, 2 ) . "\xff\xe1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 ) );
	}
	$meta = wp_read_image_metadata( $file );
	unlink( $file );
	return (int) $meta['created_timestamp'];
};
// 1778580000 is May 12, 2026, 10:00:00. Each photo below is 10 minutes (600) after the one before.
$dated = array(
	'a file with only the capture time uses it'        => array( 1778580000, $dated_photo( '2026:05:12 10:00:00', '', '' ) ),
	'the capture time wins over the digitized time'    => array( 1778580600, $dated_photo( '2026:05:12 10:10:00', '2026:05:12 15:00:00', '' ) ),
	'it wins over an IPTC date with a time zone'       => array( 1778581200, $dated_photo( '2026:05:12 10:20:00', '2026:05:12 10:20:00', '102000-0600' ) ),
	'an IPTC date alone keeps the camera\'s clock time' => array( 1778581800, $dated_photo( '', '', '103000-0600' ) ),
	'a digitized time alone is used, as before'        => array( 1778582400, $dated_photo( '', '2026:05:12 10:40:00', '' ) ),
	'a capture time of all zeros is skipped'           => array( 1778583000, $dated_photo( '0000:00:00 00:00:00', '2026:05:12 10:50:00', '' ) ),
	'a capture time left blank is skipped'             => array( 1778583600, $dated_photo( str_repeat( ' ', 19 ), '2026:05:12 11:00:00', '' ) ),
	'a capture date with no month or day is skipped'   => array( 1778585400, $dated_photo( '2026:00:00 00:00:00', '2026:05:12 11:30:00', '' ) ),
	'a capture date that does not exist is skipped'    => array( 1778586000, $dated_photo( '2026:02:31 10:00:00', '2026:05:12 11:40:00', '' ) ),
	'a file with no dates gets none, as before'        => array( 0, $dated_photo( '', '', '' ) ),
	'a photo read from a temporary copy (cloud storage) uses its capture time too' => array( 1778584200, $dated_photo( '2026:05:12 11:10:00', '2026:05:12 15:00:00', '', '' ) ),
	// 1778598000 is 15:00:00, the digitized time, which is what WordPress uses.
	'a Media Library image that is not Sunshine\'s keeps WordPress\'s date' => array( 1778598000, $dated_photo( '2026:05:12 11:20:00', '2026:05:12 15:00:00', '', '/' . gmdate( 'Y' ) ) ),
);
foreach ( $dated as $what => $pair ) {
	spc_gal_check( $what, $pair[0] === $pair[1], wp_json_encode( $pair ) );
}

// Price Level on a gallery that never had one saved (issue #39). The gallery is priced from the level
// marked default, but the edit screen showed the first level by name, and saving the gallery then
// moved it to that one. Both screens must show the level that is used.
WP_CLI::log( 'Price level of a gallery with none saved' );
$marked     = get_terms(
	array(
		'taxonomy'   => 'sunshine-product-price-level',
		'hide_empty' => false,
		'fields'     => 'ids',
		'meta_key'   => 'default',
		'meta_value' => '1',
	)
);
$first_term = wp_insert_term( '000 SPC First Level', 'sunshine-product-price-level' );
$last_term  = wp_insert_term( 'ZZZ SPC Default Level', 'sunshine-product-price-level' );
// A test site may have no level marked default. Then ours is.
if ( ! $marked ) {
	update_term_meta( $last_term['term_id'], 'default', 1 );
}
$used   = $marked ? (int) $marked[0] : (int) $last_term['term_id'];
$screen = function ( $path ) use ( $jar ) {
	return wp_remote_retrieve_body(
		wp_remote_get(
			admin_url( $path ),
			array(
				'sslverify' => false,
				'timeout'   => 60,
				'cookies'   => $jar,
			)
		)
	);
};
spc_gal_check( 'the gallery has no level saved', '' === get_post_meta( $gallery_id, 'price_level', true ) );
spc_gal_check( 'it is priced from the level marked default', $used === (int) sunshine_get_gallery( $gallery_id )->get_price_level() );
preg_match( '/<select[^>]*name="price_level".*?<\/select>/s', $screen( 'post.php?action=edit&post=' . $gallery_id ), $select );
preg_match_all( '/<option\s+selected=.selected.\s+value="(\d+)"/', isset( $select[0] ) ? $select[0] : '', $picked );
spc_gal_check( 'the edit screen shows that level', array( (string) $used ) === $picked[1], isset( $select[0] ) ? $select[0] : 'no Price Level field' );
preg_match( '/id="post-' . $gallery_id . '".*?data-field="price_level" data-value="(\d*)"/s', $screen( 'edit.php?post_type=sunshine-gallery&s=SPC+Count+Test+Gallery' ), $quick_level );
spc_gal_check( 'Quick Edit shows that level', isset( $quick_level[1] ) && (string) $used === $quick_level[1], wp_json_encode( array_slice( $quick_level, 1 ) ) );
update_post_meta( $gallery_id, 'price_level', $first_term['term_id'] );
preg_match( '/<select[^>]*name="price_level".*?<\/select>/s', $screen( 'post.php?action=edit&post=' . $gallery_id ), $select );
preg_match_all( '/<option\s+selected=.selected.\s+value="(\d+)"/', isset( $select[0] ) ? $select[0] : '', $picked );
spc_gal_check( 'a level that was saved still shows', array( (string) $first_term['term_id'] ) === $picked[1], wp_json_encode( $picked[1] ) );
wp_delete_term( $first_term['term_id'], 'sunshine-product-price-level' );
wp_delete_term( $last_term['term_id'], 'sunshine-product-price-level' );

// Regenerate Images (issue #85). "There are always a few that do not get updated", and the screen
// didn't say which. Looking into it showed something worse: before remaking a photo's sizes it
// deleted every file that started with the photo's name and had an x in it, so redoing smith.jpg
// deleted smith-alex.jpg, the original of another photo.
WP_CLI::log( 'Regenerate Images' );
$regen_id  = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_title'  => 'SPC Regenerate Test Gallery',
		'post_status' => 'publish',
	)
);
$regen_dir = wp_upload_dir()['basedir'] . '/sunshine/' . $regen_id;
wp_mkdir_p( $regen_dir );
$regen_ids = array();
foreach ( array( 'smith', 'smith-alex', 'smith-1200x900', 'smith-gone' ) as $name ) {
	$image = imagecreatetruecolor( 1200, 900 );
	imagejpeg( $image, "$regen_dir/$name.jpg" );
	$regen_ids[ $name ] = wp_insert_attachment(
		array(
			'post_title'     => $name,
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		"$regen_dir/$name.jpg",
		$regen_id
	);
	update_post_meta( $regen_ids[ $name ], 'sunshine_file_name', "$name.jpg" );
	update_post_meta( $regen_ids[ $name ], 'sunshine_watermark', 0 );
}
sunshine_get_gallery( $regen_id )->set_image_ids( array_values( $regen_ids ) );
unlink( "$regen_dir/smith-gone.jpg" );
// A size of smith.jpg left from an old setting. This one should go.
file_put_contents( "$regen_dir/smith-77x55.jpg", 'old size' );

// Thumbnail Content set to Nothing hides photo names on the site. This screen still needs them.
add_filter( 'pre_option_sunshine_show_image_data', $show_nothing );
$regenerate = new SPC_Tool_Regenerate();
$redo       = function ( $position ) use ( $regenerate, $regen_id ) {
	return $regenerate->process_batch(
		1,
		array(
			'gallery_id' => $regen_id,
			'offset'     => $position,
		)
	);
};
$first      = $redo( 0 );
clearstatcache();
spc_gal_check( 'smith.jpg is redone and named', isset( $first['log'][0]['file'] ) && 'smith' === $first['log'][0]['file'], wp_json_encode( $first ) );
spc_gal_check( 'the original of smith-alex.jpg is still there', file_exists( "$regen_dir/smith-alex.jpg" ) );
spc_gal_check( 'so is an original whose own name ends in a size', file_exists( "$regen_dir/smith-1200x900.jpg" ) );
spc_gal_check( 'an old size of smith.jpg is removed', ! file_exists( "$regen_dir/smith-77x55.jpg" ) );
$gone = $redo( 3 );
spc_gal_check( 'a photo that can\'t be redone is named', isset( $gone['errors'][0]['file'] ) && 'smith-gone' === $gone['errors'][0]['file'], wp_json_encode( $gone ) );

// The watermark file is missing on the server: the sizes get made, with no watermark on them.
$no_watermark_file = function () use ( $regen_ids ) {
	return $regen_ids['smith-gone'];
};
add_filter( 'pre_option_sunshine_watermark_image', $no_watermark_file );
update_post_meta( $regen_ids['smith-alex'], 'sunshine_watermark', 1 );
$plain = $redo( 1 );
spc_gal_check( 'a photo that should have a watermark and didn\'t get one is named', isset( $plain['errors'][0]['file'] ) && 'smith-alex' === $plain['errors'][0]['file'], wp_json_encode( $plain ) );
update_post_meta( $regen_ids['smith-alex'], 'sunshine_watermark', 0 );
$plain = $redo( 1 );
spc_gal_check( 'one set to have no watermark is fine without it', array() === $plain['errors'], wp_json_encode( $plain ) );
remove_filter( 'pre_option_sunshine_watermark_image', $no_watermark_file );
remove_filter( 'pre_option_sunshine_show_image_data', $show_nothing );

// The screen asks this when a photo's own request died.
$response = wp_remote_post(
	admin_url( 'admin-ajax.php' ),
	array(
		'sslverify' => false,
		'timeout'   => 60,
		'cookies'   => $jar,
		'body'      => array(
			'action'      => 'sunshine_regenerate_image',
			'name_only'   => 1,
			'gallery'     => $regen_id,
			'item_number' => 2,
			'security'    => wp_create_nonce( 'sunshine_regenerate_image' ),
		),
	)
);
$reply    = json_decode( wp_remote_retrieve_body( $response ), true );
spc_gal_check( 'the screen can find out which photo a stopped request was for', isset( $reply['file'] ) && 'smith-1200x900' === $reply['file'] && $regen_ids['smith-1200x900'] === $reply['image_id'], wp_remote_retrieve_body( $response ) );
foreach ( $regen_ids as $regen_image_id ) {
	wp_delete_attachment( $regen_image_id, true );
}
wp_delete_post( $regen_id, true );
array_map( 'unlink', glob( "$regen_dir/*" ) );
if ( is_dir( $regen_dir ) ) {
	rmdir( $regen_dir );
}

// The Cover design's copy of the cover photo, at most 1800px. Two save steps each tried to make it,
// and for a photo that needs no copy both tried again on every save (issue #14).
WP_CLI::log( 'Cover photo copy' );
$use_cover    = function () {
	return 'cover';
};
$writes       = 0;
$count_writes = function ( $data ) use ( &$writes ) {
	++$writes;
	return $data;
};
require_once ABSPATH . 'wp-admin/includes/image.php';
foreach ( array(
	'small' => array( 1200, 900 ),
	'large' => array( 2400, 1800 ),
) as $size => $dimensions ) {
	$upload = wp_upload_bits( "spc-cover-test-$size.jpg", null, 'x' );
	$canvas = imagecreatetruecolor( $dimensions[0], $dimensions[1] );
	imagejpeg( $canvas, $upload['file'] );
	$cover_gallery = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => "SPC Cover Test $size",
			'post_status' => 'publish',
		)
	);
	$cover_image   = wp_insert_attachment(
		array(
			'post_title'     => "spc-cover-test-$size",
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		$upload['file'],
		$cover_gallery
	);
	wp_update_attachment_metadata(
		$cover_image,
		array(
			'width'  => $dimensions[0],
			'height' => $dimensions[1],
			'file'   => _wp_relative_upload_path( $upload['file'] ),
			'sizes'  => array(),
		)
	);
	set_post_thumbnail( $cover_gallery, $cover_image );

	foreach ( array( 'theme', 'theme_gallery' ) as $setting ) {
		// Only one of the two design settings on Cover, then both.
		add_filter( 'pre_option_sunshine_' . $setting, $use_cover );
		add_filter( 'wp_update_attachment_metadata', $count_writes );
		$writes = 0;
		wp_update_post( array( 'ID' => $cover_gallery ) );
		remove_filter( 'wp_update_attachment_metadata', $count_writes );
		$metadata = wp_get_attachment_metadata( $cover_image );
		if ( 'small' === $size ) {
			spc_gal_check( "a 1200px photo gets no copy and is not saved again ($setting)", empty( $metadata['sizes']['sunshine-cover'] ) && 0 === $writes, "$writes saves" );
		} elseif ( 'theme' === $setting ) {
			$made = ! empty( $metadata['sizes']['sunshine-cover'] ) ? $metadata['sizes']['sunshine-cover'] : array( 'width' => 0 );
			spc_gal_check( 'a 2400px photo gets an 1800px copy', 1800 === (int) $made['width'] && 1350 === (int) $made['height'], wp_json_encode( $made ) );
		} else {
			spc_gal_check( 'the copy is not made again on the next save', 0 === $writes, "$writes saves" );
		}
	}
	remove_filter( 'pre_option_sunshine_theme', $use_cover );
	remove_filter( 'pre_option_sunshine_theme_gallery', $use_cover );
	wp_delete_attachment( $cover_image, true );
	wp_delete_post( $cover_gallery, true );
}

// Clean up.
WP_Session_Tokens::get_instance( $admin->ID )->destroy( $token );
unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
wp_delete_attachment( $image_ids[2], true );
wp_delete_attachment( $other_ids[0], true );
wp_delete_post( $gallery_id, true );
wp_delete_post( $other_id, true );

$t = $GLOBALS['spc_gal_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
