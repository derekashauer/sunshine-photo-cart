<?php
/**
 * Gallery tests: the photo count after deletes, and uploading a file that isn't a photo.
 *
 * - A gallery keeps its photos in a list, and its count is that list's length. A photo deleted
 *   outside Sunshine's gallery screen (Media Library, WP-CLI, another plugin) stayed on the list,
 *   so the count stayed too high (issue #71).
 * - The gallery uploader sent back nothing for a file that isn't a photo, such as a PDF the
 *   Digital Downloads add-on allows, so the screen threw a JavaScript error and never said what
 *   happened to the file (issue #87). The file is kept: Digital Downloads sends it along with the
 *   photo of the same name.
 *
 * The Media Library delete and the upload are real requests to this site.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/galleries/run.php
 *
 * Makes two galleries and some photo records (no files), uploads one small PDF, and deletes them
 * all at the end. The upload check is skipped when Digital Downloads is not active. Needs an
 * administrator account.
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
