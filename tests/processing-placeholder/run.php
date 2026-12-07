<?php
/**
 * Processing placeholder tests: what a client sees for a photo that isn't ready yet.
 *
 * With delayed image processing on, a photo waiting in the queue was shown as the same
 * missing-image picture used for broken files, so clients who opened a gallery early thought
 * the photos were broken. A queued photo now gets its own "still processing" picture, or the
 * photographer's own from Settings > Galleries. A photo whose processing failed will never
 * arrive, so it still shows as missing.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/processing-placeholder/run.php
 *
 * Makes a gallery and two image records (no files), and deletes them at the end. Puts the
 * Processing Image setting back the way it was.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_pp_t'] = array(
	'passes'   => 0,
	'failures' => 0,
);
/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param mixed  $detail What was found, shown on failure.
 */
function spc_pp_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_pp_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_pp_t']['failures'];
		WP_CLI::log( "  FAIL  $what (" . wp_json_encode( $detail ) . ')' );
	}
}

$saved_setting = SPC()->get_option( 'processing_placeholder' );

$gallery_id = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_status' => 'publish',
		'post_title'  => 'Processing placeholder test',
	)
);
$photo_id   = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'pp-photo',
		'post_status'    => 'inherit',
	),
	'sunshine/pp-test/pp-photo.jpg',
	$gallery_id
);
wp_update_attachment_metadata(
	$photo_id,
	array(
		'width'  => 3000,
		'height' => 2000,
		'file'   => 'sunshine/pp-test/pp-photo.jpg',
		'sizes'  => array(),
	)
);

// A photo still in the queue.
update_post_meta( $photo_id, '_sunshine_processing', '1' );
$src = wp_get_attachment_image_src( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'A queued photo shows the processing picture, not the missing one', false !== strpos( $src[0], '/assets/images/processing-image.png' ), $src );
spc_pp_check( 'It keeps the photo\'s shape so the page does not jump: 400x267 for a 3000x2000 photo', 400 === (int) $src[1] && 267 === (int) $src[2], $src );
$full = wp_get_attachment_image_url( $photo_id, 'full' );
spc_pp_check( 'Asking for the full size still gets the picture, never the unwatermarked original', false !== strpos( $full, '/assets/images/processing-image.png' ), $full );

// The photographer's own picture.
$custom_id = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'pp-custom',
		'post_status'    => 'inherit',
	),
	'pp-custom-placeholder.png'
);
wp_update_attachment_metadata(
	$custom_id,
	array(
		'width'  => 800,
		'height' => 600,
		'file'   => 'pp-custom-placeholder.png',
		'sizes'  => array(),
	)
);
SPC()->update_option( 'processing_placeholder', $custom_id );
$src = wp_get_attachment_image_src( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'The image picked in settings is used instead', false !== strpos( $src[0], 'pp-custom-placeholder.png' ), $src );
update_post_meta( $custom_id, '_sunshine_processing', '1' );
$src = wp_get_attachment_image_src( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'A picked image that is itself still in the queue is skipped for the default (no endless loop)', false !== strpos( $src[0], '/assets/images/processing-image.png' ), $src );
delete_post_meta( $custom_id, '_sunshine_processing' );
SPC()->update_option( 'processing_placeholder', 999999999 );
$src = wp_get_attachment_image_src( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'If that image was deleted, the default picture comes back', false !== strpos( $src[0], '/assets/images/processing-image.png' ), $src );
SPC()->update_option( 'processing_placeholder', '' );

// The filter.
$filter = function () {
	return 'https://example.com/filtered.png';
};
add_filter( 'sunshine_image_processing_placeholder_url', $filter );
$src = wp_get_attachment_image_url( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'The sunshine_image_processing_placeholder_url filter can change it', 'https://example.com/filtered.png' === $src, $src );
remove_filter( 'sunshine_image_processing_placeholder_url', $filter );

// A photo whose processing failed.
update_post_meta( $photo_id, '_sunshine_processing', 'failed' );
$src = wp_get_attachment_image_src( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'A photo that failed to process shows the missing picture, since it will never arrive', false !== strpos( $src[0], '/assets/images/missing-image.png' ), $src );

// A processed photo.
delete_post_meta( $photo_id, '_sunshine_processing' );
wp_update_attachment_metadata(
	$photo_id,
	array(
		'width'  => 3000,
		'height' => 2000,
		'file'   => 'sunshine/pp-test/pp-photo.jpg',
		'sizes'  => array(
			'sunshine-thumbnail' => array(
				'file'      => 'pp-photo-400x267.jpg',
				'width'     => 400,
				'height'    => 267,
				'mime-type' => 'image/jpeg',
			),
		),
	)
);
$src = wp_get_attachment_image_url( $photo_id, 'sunshine-thumbnail' );
spc_pp_check( 'Once processed, the real thumbnail shows', false !== strpos( (string) $src, 'sunshine/pp-test/pp-photo-400x267.jpg' ), $src );

spc_pp_check( 'The missing-image picture is unchanged', false !== strpos( sunshine_image_placeholder_url(), '/assets/images/missing-image.png' ), sunshine_image_placeholder_url() );

// Clean up.
wp_delete_attachment( $photo_id, true );
wp_delete_attachment( $custom_id, true );
wp_delete_post( $gallery_id, true );
SPC()->update_option( 'processing_placeholder', $saved_setting );

$t = $GLOBALS['spc_pp_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
